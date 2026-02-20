<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Contribute;
use App\Models\ContributeFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;

class MapLayerController extends Controller
{
    public function store(Request $request)
    {
        \Log::info('MapLayerController@store started', [
            'title' => $request->title,
            'file_count' => is_array($request->files) ? count($request->files) : 0,
            'user_id' => auth('api')->id()
        ]);

        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'organization' => 'required|string|max:255',
            'agency' => 'required|string|max:255',
            'contact_number' => 'required|string|max:255',
            'message' => 'nullable|string',
            'files' => 'required|array|max:5',
            'files.*' => 'file|extensions:kml,json,geojson,shp,zip,rar,7z|max:1048576', // Support up to 1GB for high-density layers
            'map_icon' => 'required|string',
            'map_color' => 'required|string',
            'map_header' => 'nullable|string',
            'status' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            \Log::warning('MapLayerController@store validation failed', ['errors' => $validator->errors()]);
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();

            $data = $request->only(['title', 'organization', 'agency', 'contact_number', 'message', 'map_icon', 'map_color', 'map_header']);
            $data['request_type'] = 'map_layer';
            $data['status'] = $request->status ?? 'pending';
            
            // Create contribution (using the same model but identified by request_type)
            $contribute = auth('api')->user()->contributions()->create($data);

            // Attach categories if provided
            if ($request->has('categories')) {
                $categoryIds = array_filter($request->categories);
                if (!empty($categoryIds)) {
                    // Filter out any non-map_layer categories to be safe, or just trust the ID if it comes from the frontend filter
                    // But if we want to be strict:
                     $validIds = \App\Models\Category::whereIn('id', $categoryIds)
                        ->where('type', 'map_layer')
                        ->pluck('id')
                        ->toArray();
                    
                    if (!empty($validIds)) {
                        $contribute->categories()->attach($validIds);
                    }
                }
            }

            // Attach tags if provided
            if ($request->has('tags')) {
                $tagNames = array_filter($request->tags);
                if (!empty($tagNames)) {
                    foreach ($tagNames as $tagName) {
                        $tag = \App\Models\Tag::firstOrCreate(['name' => $tagName]);
                        $contribute->tags()->attach($tag->id);
                    }
                }
            }

            // Handle file uploads — store to DigitalOcean Spaces
            if ($request->hasFile('files')) {
                foreach ($request->file('files') as $file) {
                    \Log::info('Storing file to DO Spaces', ['name' => $file->getClientOriginalName(), 'size' => $file->getSize()]);
                    $fileName = time() . '_' . uniqid() . '_' . $file->getClientOriginalName();
                    $filePath = $file->storeAs('map-layers', $fileName, 'do_spaces');
                    $fileUrl = Storage::disk('do_spaces')->url($filePath);

                    ContributeFile::create([
                        'contribute_id' => $contribute->id,
                        'file_path' => $filePath,
                        'file_url' => $fileUrl,
                        'original_name' => $file->getClientOriginalName(),
                        'file_type' => $file->getClientOriginalExtension(),
                        'file_size' => $file->getSize(),
                    ]);
                }
            }

            DB::commit();
            \Log::info('MapLayerController@store success', ['id' => $contribute->id]);

            return response()->json([
                'message' => 'Map layer submitted successfully',
                'contribute' => $contribute->load(['user', 'files', 'categories'])
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('MapLayerController@store failed', ['error' => $e->getMessage()]);
            return response()->json([
                'message' => 'Failed to submit map layer',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all map layers
     */
    public function index()
    {
        $user = auth('api')->user();
        $query = Contribute::with(['user', 'categories', 'tags', 'files'])
            ->where('request_type', 'map_layer')
            ->latest();

        if ($user && $user->role !== 'admin') {
            $query->where('user_id', $user->id);
        }

        if (request()->has('category') && !empty(request()->category)) {
            $categoryId = request()->category;
            $query->whereHas('categories', function ($q) use ($categoryId) {
                $q->where('categories.id', $categoryId);
            });
        }

        $layers = $query->get()->map(function ($layer) {
            return [
                'id' => $layer->id,
                'title' => (string) $layer->title,
                'organization' => (string) $layer->organization,
                'agency' => (string) $layer->agency,
                'contact_number' => (string) $layer->contact_number,
                'request_type' => (string) $layer->request_type,
                'message' => (string) $layer->message,
                'file_path' => (string) $layer->file_path,
                'status' => (string) $layer->status,
                'map_icon' => (string) $layer->map_icon,
                'map_color' => (string) $layer->map_color,
                'map_header' => (string) $layer->map_header,
                'created_at' => (string) $layer->created_at,
                'updated_at' => (string) $layer->updated_at,
                'user' => $layer->user ? [
                    'id' => $layer->user->id,
                    'name' => $layer->user->name,
                    'email' => $layer->user->email,
                ] : null,
                'categories' => $layer->categories ? $layer->categories->map(function ($cat) {
                    return [
                        'id' => $cat->id,
                        'name' => $cat->name,
                        'icon' => $cat->icon,
                    ];
                })->toArray() : [],
                'tags' => $layer->tags ? $layer->tags->map(function ($tag) {
                    return [
                        'id' => $tag->id,
                        'name' => $tag->name,
                    ];
                })->toArray() : [],
                'files' => $layer->files ? $layer->files->map(function ($file) use ($layer) {
                    // Build the full URL: prefer stored file_url, then try DO Spaces, fallback to local
                    $fileUrl = $file->file_url;
                    if (!$fileUrl && $file->file_path) {
                        if (Storage::disk('do_spaces')->exists($file->file_path)) {
                            $fileUrl = Storage::disk('do_spaces')->url($file->file_path);
                        } else {
                            $fileUrl = url('storage/' . $file->file_path);
                        }
                    }
                    return [
                        'id' => $file->id,
                        'original_name' => $file->original_name,
                        'file_type' => $file->file_type,
                        'file_size' => $file->file_size,
                        'formatted_size' => $file->formatted_size,
                        'file_path' => $file->file_path,
                        'file_url' => $fileUrl,
                        'download_url' => url("/api/map-layers/{$layer->id}/download/{$file->id}"),
                    ];
                })->toArray() : [],
            ];
        });

        return response()->json($layers);
    }

    /**
     * Update map layer
     */
    public function update(Request $request, $id)
    {
        try {
            $contribute = Contribute::where('request_type', 'map_layer')->findOrFail($id);

            $validator = Validator::make($request->all(), [
                'title' => 'nullable|string|max:255',
                'message' => 'nullable|string',
                'map_icon' => 'nullable|string',
                'map_color' => 'nullable|string',
                'map_header' => 'nullable|string',
                'categories' => 'nullable|array',
                'status' => 'nullable|in:pending,approved,rejected',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            if ($request->has('status')) {
                $newStatus = $request->status;
                $user = auth('api')->user();

                if ($newStatus === 'approved') {
                    $approvals = $contribute->approvals ?? [];
                    
                    // Check if already approved by this user
                    $alreadyApproved = false;
                    foreach ($approvals as $approval) {
                        if (isset($approval['user_id']) && $approval['user_id'] === $user->id) {
                            $alreadyApproved = true;
                            break;
                        }
                    }

                    if (!$alreadyApproved) {
                        $approvals[] = [
                            'user_id' => $user->id,
                            'name' => $user->name,
                            'at' => now()->toDateTimeString(),
                        ];
                        $contribute->approvals = $approvals;
                    }

                    // If we have 2 or more approvals, set status to approved
                    if (count($approvals) >= 2) {
                        $contribute->status = 'approved';
                    } else {
                        $contribute->status = 'pending'; // Stay pending until 2 approvals
                    }
                } elseif ($newStatus === 'rejected' || $newStatus === 'disapproved') {
                    $contribute->status = 'rejected';
                } else {
                    $contribute->status = $newStatus;
                }
                
                $contribute->save();
            }

            $contribute->title = $request->input('title', $contribute->title);
            $contribute->message = $request->input('message', $contribute->message);
            $contribute->map_icon = $request->input('map_icon', $contribute->map_icon);
            $contribute->map_color = $request->input('map_color', $contribute->map_color);
            $contribute->map_header = $request->input('map_header', $contribute->map_header);
            $contribute->save();

            if ($request->has('categories')) {
                $categoryIds = [];
                foreach ($request->categories as $item) {
                    try {
                        if (is_numeric($item)) {
                            $categoryIds[] = (int)$item;
                        } else {
                            // Specify type='map_layer' for map layer categories
                            $category = \App\Models\Category::firstOrCreate(
                                ['name' => trim($item), 'type' => 'map_layer']
                            );
                            $categoryIds[] = $category->id;
                        }
                    } catch (\Exception $e) {
                        \Log::error('Error processing map layer category', ['item' => $item, 'error' => $e->getMessage()]);
                    }
                }
                if (!empty($categoryIds)) {
                    $contribute->categories()->sync($categoryIds);
                }
            }

            return response()->json([
                'message' => 'Map layer updated successfully',
                'contribute' => $contribute->load(['user', 'categories', 'tags', 'files'])
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error updating map layer',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete map layer
     */
    public function destroy($id)
    {
        try {
            $contribute = Contribute::where('request_type', 'map_layer')->with('files')->findOrFail($id);

            // Authorization
            $user = auth('api')->user();
            if ($user->role !== 'admin' && $contribute->user_id !== $user->id) {
                return response()->json(['message' => 'Unauthorized'], 403);
            }

            foreach ($contribute->files as $file) {
                // Try deleting from DO Spaces first, then fallback to local
                if (Storage::disk('do_spaces')->exists($file->file_path)) {
                    Storage::disk('do_spaces')->delete($file->file_path);
                } else {
                    Storage::disk('public')->delete($file->file_path);
                }
            }

            $contribute->delete();

            return response()->json(['message' => 'Map layer deleted successfully']);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error deleting map layer',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get only approved map layers for the public map page
     */
    public function approved()
    {
        $mapLayers = Contribute::with(['user', 'categories', 'tags', 'files'])
            ->where('request_type', 'map_layer')
            ->where('status', 'approved')
            ->latest()
            ->get()
            ->map(function ($layer) {
                $layerArray = $layer->toArray();
                // Add download_url to each file
                if (isset($layerArray['files'])) {
                    $layerArray['files'] = collect($layerArray['files'])->map(function ($file) use ($layer) {
                        $file['download_url'] = url("/api/map-layers/{$layer->id}/download/{$file['id']}");
                        return $file;
                    })->toArray();
                }
                return $layerArray;
            });

        return response()->json(['data' => $mapLayers]);
    }
}
