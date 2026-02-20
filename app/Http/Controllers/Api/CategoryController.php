<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Contribute;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;

class CategoryController extends Controller
{
    /**
     * Get a single category
     */
    public function show($id)
    {
        try {
            $category = Category::withCount([
                'contributes' => function ($query) {
                    $query->where('status', 'approved');
                }
            ])->where('id', $id)
            ->firstOrFail();

            return response()->json([
                'id' => $category->id,
                'name' => $category->name,
                'type' => $category->type,
                'slug' => Str::slug($category->name),
                'datasets_count' => $category->contributes_count ?? 0,
                'description' => $category->description ?? $this->getCategoryDescription($category->name),
                'icon' => $category->icon ?? $this->getCategoryIcon($category->name),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Category not found',
                'error' => $e->getMessage()
            ], 404);
        }
    }

    /**
     * Delete a category and all associated contributions/files
     */
    public function destroy($id)
    {
        try {
            $category = Category::with('contributes.files')->findOrFail($id);

            // Delete all associated contributions and their files
            foreach ($category->contributes as $contribute) {
                // Delete files from storage
                foreach ($contribute->files as $file) {
                    Storage::disk('public')->delete($file->file_path);
                }
                
                // Delete the contribution itself
                $contribute->delete();
            }

            // Finally delete the category
            $category->delete();

            return response()->json([
                'message' => 'Category and all associated map layers deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to delete category',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all categories with dataset counts
     */
    public function index(Request $request)
    {
        $query = Category::withCount([
            'contributes' => function ($query) {
                $query->where('status', 'approved');
            }
        ]);

        if ($request->has('type')) {
            $query->where('type', $request->type);
        }

        $categories = $query->orderBy('name')->get()->map(function ($category) {
            return [
                'id' => $category->id,
                'name' => $category->name,
                'type' => $category->type ?? 'dataset', // Default to dataset if null
                'slug' => Str::slug($category->name),
                'datasets_count' => $category->contributes_count ?? 0,
                'description' => $category->description ?? $this->getCategoryDescription($category->name),
                'icon' => $category->icon ?? $this->getCategoryIcon($category->name),
            ];
        });

        return response()->json($categories);
    }

    /**
     * Store a new category
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'nullable|string|max:50',
            'icon' => 'required|string|max:50',
            'description' => 'nullable|string|max:500',
        ]);

        // Check for uniqueness based on name AND type
        $type = $validated['type'] ?? 'dataset';
        $exists = Category::where('name', $validated['name'])
            ->where('type', $type)
            ->exists();

        if ($exists) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => [
                    'name' => ['The category name has already been taken for this type.']
                ]
            ], 422);
        }

        if (!isset($validated['type'])) {
            $validated['type'] = 'dataset';
        }

        $category = Category::create($validated);

        return response()->json([
            'message' => 'Category created successfully',
            'category' => [
                'id' => $category->id,
                'name' => $category->name,
                'type' => $category->type,
                'slug' => Str::slug($category->name),
                'icon' => $category->icon,
                'description' => $category->description,
                'datasets_count' => 0,
            ],
        ], 201);
    }

    /**
     * Find existing category or create new one
     */
    public function findOrCreate(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'nullable|string|max:50',
        ]);

        $type = $validated['type'] ?? 'dataset';

        $category = Category::firstOrCreate(
            ['name' => $validated['name'], 'type' => $type]
        );

        return response()->json([
            'category' => $category,
            'created' => $category->wasRecentlyCreated,
        ]);
    }

    /**
     * Get category description based on name
     * Fallback for old categories without description
     */
    private function getCategoryDescription(string $name): string
    {
        $descriptions = [
            'Education' => 'Schools, enrollment, and educational facilities data',
            'Population & Demographics' => 'Census, age distribution, and socioeconomic indicators',
            'Health & Hospitals' => 'Healthcare facilities, health workers, and health statistics',
            'Infrastructure' => 'Roads, bridges, public buildings, and utilities',
            'Agriculture & Fisheries' => 'Farmland, crop production, and agricultural data',
            'Environment' => 'Forest cover, watersheds, and environmental monitoring',
            'Business & Economy' => 'Business registration, investment, and economic indicators',
            'Governance & Budget' => 'Budget, expenditures, bids, and procurement data',
            'Public Safety' => 'Police, fire stations, and emergency response data',
            'Transportation' => 'Public transport, traffic, and mobility data',
            'Tourism' => 'Tourist attractions, accommodations, and visitor statistics',
            'Social Services' => 'Welfare programs, community services, and assistance data',
            'Technology & Innovation' => 'Digital infrastructure, IT projects, and innovation initiatives',
            'Energy' => 'Power generation, distribution, and energy consumption data',
            'Water Resources' => 'Water supply, distribution, and quality monitoring',
            'Finance & Revenue' => 'Tax collection, revenue sources, and financial reports',
            'Housing & Urban Development' => 'Housing projects, urban planning, and land use data',
            'Public Records' => 'Official documents, permits, and administrative records',
            'Climate & Weather' => 'Weather patterns, climate data, and meteorological information',
            'Culture & Heritage' => 'Cultural sites, heritage preservation, and arts programs',
            'Geography & Maps' => 'Geographical information, topography, and mapping data',
            'Open Data' => 'General open data resources and datasets',
        ];

        return $descriptions[$name] ?? 'Data related to ' . strtolower($name);
    }

    /**
     * Get icon name for category based on name
     * Fallback for old categories without icon
     */
    private function getCategoryIcon(string $name): string
    {
        $icons = [
            'Education' => 'GraduationCap',
            'Population & Demographics' => 'Users',
            'Health & Hospitals' => 'Heart',
            'Infrastructure' => 'Building2',
            'Agriculture & Fisheries' => 'Wheat',
            'Environment' => 'TreePine',
            'Business & Economy' => 'TrendingUp',
            'Governance & Budget' => 'Landmark',
            'Public Safety' => 'Shield',
            'Transportation' => 'AlertTriangle',
            'Tourism' => 'HeartHandshake',
            'Social Services' => 'HeartHandshake',
            'Technology & Innovation' => 'Wifi',
            'Energy' => 'Droplets',
            'Water Resources' => 'Droplets',
            'Finance & Revenue' => 'Banknote',
            'Housing & Urban Development' => 'Home',
            'Public Records' => 'Eye',
            'Climate & Weather' => 'Cloud',
            'Culture & Heritage' => 'BookOpen',
            'Geography & Maps' => 'MapPin',
            'Open Data' => 'Database',
        ];

        return $icons[$name] ?? 'Database';
    }
}