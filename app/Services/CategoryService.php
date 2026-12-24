<?php

namespace App\Services;

use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class CategoryService
{
    /** Internal holding category for imported products that still need review. */
    public const REVIEW_CATEGORY = 'Catalogue review';

    /**
     * List categories ordered by name. Non-admins do not see the review category.
     * productCount is what this viewer can buy, so the shop can leave out empty ones.
     */
    public function listAll(?User $viewer = null)
    {
        return Category::orderBy('name')
            ->when(! $viewer?->isAdmin(), fn ($q) => $q->where('name', '!=', self::REVIEW_CATEGORY))
            ->withCount(['products as products_count' => fn (Builder $products) => $products->availableTo($viewer)])
            ->get()
            ->map(fn (Category $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'productCount' => (int) $category->products_count,
                'createdAt' => $category->created_at,
                'updatedAt' => $category->updated_at,
            ]);
    }

    /**
     * Create a new category.
     */
    public function create(array $validated): Category
    {
        return Category::create($validated);
    }

    /**
     * Update an existing category.
     */
    public function update($id, array $validated): Category
    {
        $category = Category::findOrFail($id);
        $category->update($validated);

        return $category;
    }

    /**
     * Delete a category if it has no associated products.
     */
    public function delete($id): array
    {
        $category = Category::findOrFail($id);

        if ($category->products()->exists()) {
            return ['deleted' => false, 'error' => 'Cannot delete category with existing products'];
        }

        $category->delete();

        return ['deleted' => true];
    }
}
