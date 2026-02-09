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
    /**
     * Store a new map layer contribution
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'organization' => 'required|string|max:255',
            'agency' => 'required|string|max:255',
            'contact_number' => 'required|string|max:255',
            'message' => 'nullable|string',
            'files' => 'required|array|max:5',
            'files.*' => 'file|extensions:kml,json,geojson,shp|max:307200', // Support up to 300MB for high-density layers (Buildings)
            'map_icon' => 'required|string',
            'map_color' => 'required|string',
            'map_header' => 'nullable|string',
            'status' => 'nullable|string',
        ]);

        if ($validator->fails()) {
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
                    $contribute->categories()->attach($categoryIds);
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

            // Handle file uploads
            if ($request->hasFile('files')) {
                foreach ($request->file('files') as $file) {
                    $fileName = time() . '_' . uniqid() . '_' . $file->getClientOriginalName();
                    $filePath = $file->storeAs('uploads', $fileName, 'public');

                    ContributeFile::create([
                        'contribute_id' => $contribute->id,
                        'file_path' => $filePath,
                        'original_name' => $file->getClientOriginalName(),
                        'file_type' => $file->getClientOriginalExtension(),
                        'file_size' => $file->getSize(),
                    ]);
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Map layer submitted successfully',
                'contribute' => $contribute->load(['user', 'files', 'categories'])
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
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
        $query = Contribute::with(['user', 'categories', 'tags', 'files'])
            ->where('request_type', 'map_layer')
            ->latest();

        $user = auth('api')->user();
        if ($user && $user->role !== 'admin') {
            $query->where('user_id', $user->id);
        }

        return response()->json($query->get());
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

            $updateData = $request->only(['title', 'message', 'map_icon', 'map_color', 'map_header', 'status']);
            $contribute->update($updateData);

            if ($request->has('categories')) {
                $contribute->categories()->sync($request->categories);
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
                Storage::disk('public')->delete($file->file_path);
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
            ->get();

        return response()->json(['data' => $mapLayers]);
    }
}
