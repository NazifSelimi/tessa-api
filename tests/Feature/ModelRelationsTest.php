<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every relation on every model points at tables and columns that really exist.
 * A relation to a dropped table only fails the day someone uses it; this finds it now.
 */
class ModelRelationsTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: Relation}> */
    private function relations(): array
    {
        $found = [];
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\' . basename($file, '.php');
            if (!is_subclass_of($class, Model::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $model = new $class();
            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->class !== $class || $method->getNumberOfParameters() > 0 || $method->isStatic()) {
                    continue;
                }
                $type = $method->getReturnType();
                $declared = $type instanceof \ReflectionNamedType ? $type->getName() : '';
                if (!is_a($declared, Relation::class, true) && !str_contains((string) file_get_contents($file), 'function ' . $method->name . '()')) {
                    continue;
                }
                try {
                    $relation = $model->{$method->name}();
                } catch (\Throwable) {
                    continue;
                }
                if ($relation instanceof Relation) {
                    $found[] = [$class, $method->name, $relation];
                }
            }
        }

        return $found;
    }

    #[Test]
    public function every_relation_points_at_real_tables_and_columns(): void
    {
        $relations = $this->relations();
        $this->assertGreaterThan(40, count($relations), 'relation discovery broke');
        $broken = [];

        foreach ($relations as [$class, $name, $relation]) {
            $label = class_basename($class) . '::' . $name . '()';
            if ($relation instanceof MorphTo) {
                continue;
            }
            $related = $relation->getRelated()->getTable();
            if (!Schema::hasTable($related)) {
                $broken[] = "$label: table {$related} is missing";
                continue;
            }
            if ($relation instanceof BelongsToMany) {
                $pivot = $relation->getTable();
                foreach ([$relation->getForeignPivotKeyName(), $relation->getRelatedPivotKeyName()] as $column) {
                    if (!Schema::hasColumn($pivot, $column)) {
                        $broken[] = "$label: pivot {$pivot}.{$column} is missing";
                    }
                }
            } elseif ($relation instanceof BelongsTo) {
                if (!Schema::hasColumn($relation->getParent()->getTable(), $relation->getForeignKeyName())) {
                    $broken[] = "$label: column {$relation->getParent()->getTable()}.{$relation->getForeignKeyName()} is missing";
                }
            } elseif ($relation instanceof HasOneOrMany) {
                if (!Schema::hasColumn($related, $relation->getForeignKeyName())) {
                    $broken[] = "$label: column {$related}.{$relation->getForeignKeyName()} is missing";
                }
            }
        }

        $this->assertSame([], $broken, "Relations pointing at nothing:\n" . implode("\n", $broken));
    }

    #[Test]
    public function a_product_lists_the_orders_it_was_bought_in(): void
    {
        $this->app['db']->beginTransaction();
        try {
            $product = \App\Models\Product::factory()->create();
            $order = \App\Models\Order::factory()->create();
            \App\Models\Item::query()->insert(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 3, 'price' => 250, 'created_at' => now(), 'updated_at' => now()]);

            $found = $product->orders()->get();

            $this->assertSame([$order->id], $found->pluck('id')->all());
            $this->assertSame(3, (int) $found->first()->pivot->quantity);
        } finally {
            $this->app['db']->rollBack();
        }
    }
}
