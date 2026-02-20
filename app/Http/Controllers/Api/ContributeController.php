<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Contribute;
use App\Models\ContributeFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ContributeController extends Controller
{
    /**
     * Store a new contribution with multiple files (authenticated users only)
     * Status is automatically set to 'pending'
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'organization' => 'required|string|max:255',
            'agency' => 'required|string|max:255',
            'contact_number' => 'required|string|max:255',
            'request_type' => 'required|string|max:255',
            'message' => 'required|string',
            'files' => 'nullable|array|max:5', // Max 5 files
            'files.*' => 'file|extensions:xlsx,xls,csv|max:10240', // Each file max 10MB
        ]);

        if ($validator->fails()) {
            \Log::error('Contribution validation failed', [
                'errors' => $validator->errors()->toArray(),
                'input' => $request->except(['files'])
            ]);
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();

            $data = $request->only(['title', 'organization', 'agency', 'contact_number', 'request_type', 'message']);
            $data['status'] = $request->status ?? 'pending';

            // Create contribution
            $contribute = auth('api')->user()->contributions()->create($data);

            // Attach categories if provided
            if ($request->has('categories')) {
                $categoryIds = array_filter($request->categories);
                if (!empty($categoryIds)) {

                     // Filter out any non-dataset categories
                     $validIds = \App\Models\Category::whereIn('id', $categoryIds)
                        ->where('type', 'dataset')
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

            // Handle multiple file uploads
            if ($request->hasFile('files')) {
                $uploadedFiles = [];

                foreach ($request->file('files') as $file) {
                    $fileName = time() . '_' . uniqid() . '_' . $file->getClientOriginalName();
                    $filePath = $file->storeAs('uploads', $fileName, 'public');

                    // Create file record
                    $contributeFile = ContributeFile::create([
                        'contribute_id' => $contribute->id,
                        'file_path' => $filePath,
                        'original_name' => $file->getClientOriginalName(),
                        'file_type' => $file->getClientOriginalExtension(),
                        'file_size' => $file->getSize(),
                    ]);

                    $uploadedFiles[] = $contributeFile;
                }

                // For backward compatibility, store first file path in main table
                if (count($uploadedFiles) > 0) {
                    $contribute->file_path = $uploadedFiles[0]->file_path;
                    $contribute->save();
                }
            }

            DB::commit();

            // Load relationships for response
            $contribute->load(['user', 'files']);

            return response()->json([
                'message' => 'Contribution submitted successfully and is pending review',
                'contribute' => $contribute,
                'files_count' => $contribute->files->count()
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to submit contribution',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function index()
    {
        $query = Contribute::with(['user', 'categories', 'tags', 'files'])
            ->where('request_type', '!=', 'map_layer')
            ->latest();

        // Filter by user if not admin
        $user = auth('api')->user();
        if ($user && $user->role !== 'admin') {
            $query->where('user_id', $user->id);
        }

        if (request()->has('category') && !empty(request()->category)) {
            $categoryId = request()->category;
            $query->whereHas('categories', function ($q) use ($categoryId) {
                $q->where('categories.id', $categoryId);
            });
        }

        $contributes = $query->get()
            ->map(function ($contribute) {
                return [
                    'id' => $contribute->id,
                    'title' => $contribute->title,
                    'organization' => $contribute->organization,
                    'agency' => $contribute->agency,
                    'contact_number' => $contribute->contact_number,
                    'request_type' => $contribute->request_type,
                    'message' => $contribute->message,
                    'file_path' => $contribute->file_path,
                    'status' => $contribute->status,
                    'chart_type' => $contribute->chart_type,
                    'map_icon' => $contribute->map_icon,
                    'map_color' => $contribute->map_color,
                    'map_header' => $contribute->map_header,
                    'approvals' => $contribute->approvals ?? [],
                    'created_at' => $contribute->created_at,
                    'updated_at' => $contribute->updated_at,
                    'user' => [
                        'id' => $contribute->user->id,
                        'name' => $contribute->user->name,
                        'email' => $contribute->user->email,
                    ],
                    'categories' => $contribute->categories->map(function ($cat) {
                        return [
                            'id' => $cat->id,
                            'name' => $cat->name,
                            'icon' => $cat->icon,
                        ];
                    }),
                    'tags' => $contribute->tags->map(function ($tag) {
                        return [
                            'id' => $tag->id,
                            'name' => $tag->name,
                        ];
                    }),
                    'files' => $contribute->files->map(function ($file) {
                        return [
                            'id' => $file->id,
                            'original_name' => $file->original_name,
                            'file_type' => $file->file_type,
                            'file_size' => $file->file_size,
                            'formatted_size' => $file->formatted_size,
                            'file_path' => $file->file_path,
                        ];
                    }),
                ];
            });

        return response()->json($contributes);
    }

    public function show($id)
    {
        $contribute = Contribute::with(['user', 'categories', 'tags', 'files'])->findOrFail($id);
        
        $data = $contribute->toArray();
        $files = $contribute->files->map(function ($file) {
            $fileData = $file->toArray();
            if (in_array($file->file_type, ['xlsx', 'xls'])) {
                $filePath = storage_path('app/public/' . $file->file_path);
                if (file_exists($filePath)) {
                    $fileData['sheet_names'] = $this->getExcelSheetNames($filePath);
                }
            }
            return $fileData;
        });
        
        $data['files'] = $files;

        return response()->json($data);
    }

    /**
     * Get sheet names from an Excel file efficiently
     */
    private function getExcelSheetNames($filePath)
    {
        try {
            $reader = IOFactory::createReaderForFile($filePath);
            return $reader->listWorksheetNames($filePath);
        } catch (\Exception $e) {
            \Log::error('Failed to get Excel sheet names', [
                'path' => $filePath,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $contribute = Contribute::findOrFail($id);

            $validator = Validator::make($request->all(), [
                'status' => 'nullable|in:pending,approved,rejected',
                'title' => 'nullable|string|max:255',
                'message' => 'nullable|string',
                'chart_type' => 'nullable|string|in:line,bar,area,pie',
                'categories' => 'nullable|array',
                'tags' => 'nullable|array',
            ]);

            if ($validator->fails()) {
                \Log::error('Validation failed', ['errors' => $validator->errors()]);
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
                    // Optional: Reset approvals on rejection? 
                    // The user said "if an admin clicks Reject, the submission will be rejected immediately"
                    // So we set status to rejected. We might want to keep the partial approvals for history, 
                    // but they won't matter anymore.
                } else {
                    $contribute->status = $newStatus;
                }
                
                $contribute->save();
            }

            if ($request->has('title')) {
                $contribute->title = $request->title;
                $contribute->save();
            }

            if ($request->has('message')) {
                $contribute->message = $request->message;
                $contribute->save();
            }

            if ($request->has('chart_type')) {
                $contribute->chart_type = $request->chart_type;
                $contribute->save();
            }

            if ($request->has('categories')) {
                $categoryIds = [];
                foreach ($request->categories as $item) {
                    try {
                        if (is_numeric($item)) {
                            $categoryIds[] = (int)$item;
                        } else {
                            $category = \App\Models\Category::firstOrCreate(
                                ['name' => trim($item), 'type' => 'dataset']
                            );
                            $categoryIds[] = $category->id;
                        }
                    } catch (\Exception $e) {
                        \Log::error('Error processing category', ['item' => $item, 'error' => $e->getMessage()]);
                    }
                }
                if (!empty($categoryIds)) {
                    $contribute->categories()->sync($categoryIds);
                }
            }

            if ($request->has('tags')) {
                $tagIds = [];
                foreach ($request->tags as $item) {
                    try {
                        if (is_numeric($item)) {
                            $tagIds[] = (int)$item;
                        } else {
                            $tag = \App\Models\Tag::firstOrCreate(['name' => trim($item)]);
                            $tagIds[] = $tag->id;
                        }
                    } catch (\Exception $e) {
                        \Log::error('Error processing tag', ['item' => $item, 'error' => $e->getMessage()]);
                    }
                }
                if (!empty($tagIds)) {
                    $contribute->tags()->sync($tagIds);
                }
            }

            $contribute->load(['user', 'categories', 'tags', 'files']);

            return response()->json([
                'message' => 'Contribution updated successfully',
                'contribute' => $contribute
            ]);
        } catch (\Exception $e) {
            \Log::error('Error updating contribution', [
                'id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'message' => 'Error updating contribution: ' . $e->getMessage(),
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function publicLeaderboard()
    {
        $leaders = Contribute::select('user_id')
            ->selectRaw('COUNT(*) as total_contributions')
            ->selectRaw('MAX(created_at) as last_contribution_date')
            ->where('status', 'approved')
            ->groupBy('user_id')
            ->orderByDesc('total_contributions')
            ->limit(10)
            ->get();

        $result = $leaders->map(function ($item) {
            $user = \App\Models\User::find($item->user_id);
            $lastContrib = Contribute::where('user_id', $item->user_id)
                ->where('status', 'approved')
                ->where('request_type', '!=', 'map_layer')
                ->latest()
                ->first();

            // Get breakdown of request types for this user
            $requestTypes = Contribute::where('user_id', $item->user_id)
                ->where('status', 'approved')
                ->select('request_type', DB::raw('count(*) as count'))
                ->groupBy('request_type')
                ->pluck('count', 'request_type');

            return [
                'user' => [
                    'name' => $user->name ?? 'Unknown',
                    'email' => $user->email ?? '',
                ],
                'organization' => $lastContrib->organization ?? 'Independent',
                'total' => (int) $item->total_contributions,
                'request_types' => $requestTypes,
                'last_title' => $lastContrib->title ?? null,
                'last_date' => $lastContrib->created_at ?? null,
            ];
        });

        return response()->json($result);
    }

    public function approved(Request $request)
    {
        $query = Contribute::with(['user', 'categories', 'tags', 'files'])
            ->where('status', 'approved');

        // Search Filter
        if ($request->has('q') && !empty($request->q)) {
            $search = $request->q;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('message', 'like', "%{$search}%")
                  ->orWhere('organization', 'like', "%{$search}%")
                  ->orWhereHas('tags', function ($tagQuery) use ($search) {
                      $tagQuery->where('name', 'like', "%{$search}%");
                  })
                  ->orWhereHas('categories', function ($catQuery) use ($search) {
                      $catQuery->where('name', 'like', "%{$search}%");
                  });
            });
        }

        // Category Filter
        if ($request->has('categories') && !empty($request->categories)) {
            $categories = is_array($request->categories) ? $request->categories : explode(',', $request->categories);
            $query->whereHas('categories', function ($catQuery) use ($categories) {
                $catQuery->whereIn('name', $categories);
            });
        }

        // Request Type Filter
        if ($request->has('types') && !empty($request->types)) {
            $types = is_array($request->types) ? $request->types : explode(',', $request->types);
            $query->whereIn('request_type', $types);
        }

        // Tag Filter
        if ($request->has('tags') && !empty($request->tags)) {
            $tags = is_array($request->tags) ? $request->tags : explode(',', $request->tags);
            $query->whereHas('tags', function ($tagQuery) use ($tags) {
                $tagQuery->whereIn('name', $tags);
            });
        }

        // Sorting
        $sortBy = $request->get('sort', 'recent');
        if ($sortBy === 'name') {
            $query->orderBy('title', 'asc');
        } elseif ($sortBy === 'organization') {
            $query->orderBy('organization', 'asc');
        } else {
            $query->latest();
        }

        $perPage = $request->get('per_page', 6);
        $contributes = $query->paginate($perPage);

        return response()->json($contributes);
    }

    /**
     * Get all unique request types from approved contributions
     */
    public function getRequestTypes()
    {
        $types = Contribute::where('status', 'approved')
            ->whereNotNull('request_type')
            ->distinct()
            ->pluck('request_type');

        return response()->json($types);
    }

    public function showApproved($id)
    {
        $contribute = Contribute::with(['user', 'categories', 'tags', 'files'])
            ->where('id', $id)
            ->where('status', 'approved')
            ->firstOrFail();

        $data = $contribute->toArray();
        $files = $contribute->files->map(function ($file) {
            $fileData = $file->toArray();
            if (in_array($file->file_type, ['xlsx', 'xls'])) {
                $filePath = storage_path('app/public/' . $file->file_path);
                if (file_exists($filePath)) {
                    $fileData['sheet_names'] = $this->getExcelSheetNames($filePath);
                }
            }
            return $fileData;
        });
        
        $data['files'] = $files;

        return response()->json($data);
    }

    public function myContributions()
    {
        $contributes = auth('api')->user()
            ->contributions()
            ->with(['categories', 'tags', 'files'])
            ->latest()
            ->get();

        return response()->json($contributes);
    }

    /**
     * Get file data for a specific file in a contribution
     */
    public function getFileData($id, $fileId = null)
    {
        try {
            $contribute = Contribute::with(['user', 'categories', 'tags', 'files'])
                ->where('status', 'approved')
                ->findOrFail($id);

            // If fileId is provided, get specific file; otherwise get first file
            if ($fileId) {
                $file = ContributeFile::where('contribute_id', $id)
                    ->where('id', $fileId)
                    ->firstOrFail();
            } else {
                $file = $contribute->files()->first();

                if (!$file) {
                    // Fallback to old file_path if no files exist
                    if (!$contribute->file_path) {
                        return response()->json(['error' => 'No file associated with this contribution'], 404);
                    }
                    return $this->parseFileFromPath($contribute->file_path);
                }
            }

            $filePath = storage_path('app/public/' . $file->file_path);

            if (!file_exists($filePath)) {
                return response()->json(['error' => 'File not found'], 404);
            }

            $parsedData = $this->parseFile($filePath, $file->file_type);

            // Structure response to include multi-sheet support
            $response = [
                'success' => true,
                'file_info' => [
                    'id' => $file->id,
                    'name' => $file->original_name,
                    'type' => $file->file_type,
                    'size' => $file->formatted_size,
                ],
                'file_type' => $file->file_type,
            ];

            if ($file->file_type === 'xlsx' || $file->file_type === 'xls') {
                $response['sheets'] = $parsedData['sheets'];
                // Default data (backward compatibility) uses the first sheet
                $defaultSheet = $parsedData['sheets'][0] ?? ['headers' => [], 'rows' => []];
                $response['headers'] = $defaultSheet['headers'];
                $response['rows'] = $defaultSheet['rows'];
                $response['data'] = $defaultSheet;
            } else {
                $response['headers'] = $parsedData['headers'];
                $response['rows'] = $parsedData['rows'];
                $response['data'] = $parsedData;
            }

            return response()->json($response);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to parse file: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Parse file based on extension
     */
    private function parseFile($filePath, $extension)
    {
        if ($extension === 'csv') {
            return $this->parseCsv($filePath);
        } elseif (in_array($extension, ['xlsx', 'xls'])) {
            return $this->parseExcel($filePath);
        }

        throw new \Exception('Unsupported file format');
    }

    private function parseCsv($filePath)
    {
        $rows = [];
        $headers = [];

        if (($handle = fopen($filePath, 'r')) !== false) {
            $headers = fgetcsv($handle);
            $headers = array_map('trim', $headers);

            $rowCount = 0;
            while (($row = fgetcsv($handle)) !== false && $rowCount < 1000) {
                $rowData = [];
                $hasData = false;

                foreach ($headers as $index => $header) {
                    $value = isset($row[$index]) ? trim($row[$index]) : null;

                    if ($value !== null && $value !== '') {
                        $hasData = true;
                    }

                    if (is_numeric($value)) {
                        $value = $value + 0;
                    }
                    $rowData[$header] = $value;
                }

                if ($hasData) {
                    $rows[] = $rowData;
                    $rowCount++;
                }
            }
            fclose($handle);
        }

        return [
            'headers' => $headers,
            'rows' => $rows
        ];
    }

    private function parseExcel($filePath)
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheets = [];

        foreach ($spreadsheet->getSheetNames() as $sheetName) {
            $worksheet = $spreadsheet->getSheetByName($sheetName);
            // Read up to 1000 rows regardless of getHighestRow (which can miss sparse data)
            $maxRowToRead = 1000;
            $highestColumn = $worksheet->getHighestColumn();

            $rows = [];
            $headers = [];

            // Get headers from first row
            $headerRowRaw = $worksheet->rangeToArray('A1:' . $highestColumn . '1', null, true, false)[0];
            $headerMap = []; // Stores column_index => header_name
            foreach ($headerRowRaw as $index => $val) {
                $cleanVal = trim($val ?? "");
                if (!empty($cleanVal)) {
                    $headerMap[$index] = $cleanVal;
                }
            }
            $headers = array_values($headerMap);

            // Read all rows up to maxRowToRead
            for ($rowNum = 2; $rowNum <= $maxRowToRead; $rowNum++) {
                $rowData = [];
                $cells = $worksheet->rangeToArray('A' . $rowNum . ':' . $highestColumn . $rowNum, null, true, false)[0];

                // Check if entire row is empty first
                $rowHasAnyData = false;
                foreach ($cells as $cell) {
                    if ($cell !== null && trim($cell) !== '') {
                        $rowHasAnyData = true;
                        break;
                    }
                }
                
                // Skip completely empty rows
                if (!$rowHasAnyData) {
                    continue;
                }

                // Build row data from header map
                foreach ($headerMap as $colIndex => $headerName) {
                    $value = isset($cells[$colIndex]) ? $cells[$colIndex] : null;

                    if (is_string($value)) {
                        $value = trim($value);
                    }

                    if (is_numeric($value)) {
                        $value = $value + 0;
                    }
                    $rowData[$headerName] = $value;
                }

                $rows[] = $rowData;
            }

            $sheets[] = [
                'name' => $sheetName,
                'headers' => $headers,
                'rows' => $rows
            ];
            
            \Log::info('Parsed Excel sheet', [
                'sheet_name' => $sheetName,
                'headers_count' => count($headers),
                'rows_count' => count($rows),
                'max_row_scanned' => $maxRowToRead
            ]);
        }

        return [
            'sheets' => $sheets
        ];
    }
    /**
     * Get platform-wide statistics for the home page
     */
    public function getStatistics()
    {
        try {
            // 1. Number of approved datasets (contributions)
            $datasetsCount = Contribute::where('status', 'approved')
                ->count();

            // 2. Number of resources (files associated with approved contributions)
            $resourcesCount = ContributeFile::whereHas('contribute', function ($query) {
                $query->where('status', 'approved');
            })->count();

            // 3. Number of unique publishers (unique organizations)
            $publishersCount = Contribute::where('status', 'approved')
                ->distinct('organization')
                ->count('organization');

            // 4. Total size of all approved data
            $totalSizeBytes = ContributeFile::whereHas('contribute', function ($query) {
                $query->where('status', 'approved');
            })->sum('file_size');

            return response()->json([
                'datasets' => $datasetsCount,
                'resources' => $resourcesCount,
                'publishers' => $publishersCount,
                'total_size' => $this->formatBytes($totalSizeBytes),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to fetch statistics',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get platform-wide statistics for the admin dashboard
     */
    public function getAdminStatistics()
    {
        try {
            $user = auth('api')->user();
            $query = Contribute::query();

            // If TSU user, only count their own uploads
            if ($user && $user->role === 'TSU') {
                $query->where('user_id', $user->id);
            }

            $totalSubmissions = (clone $query)->count();
            $pending = (clone $query)->where('status', 'pending')->count();
            $approved = (clone $query)->where('status', 'approved')->count();
            $rejected = (clone $query)->where('status', 'rejected')->count();

            return response()->json([
                'totalSubmissions' => $totalSubmissions,
                'pending' => $pending,
                'approved' => $approved,
                'rejected' => $rejected
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to fetch admin statistics',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a contribution and its associated files
     */
    public function destroy($id)
    {
        try {
            $contribute = Contribute::with('files')->findOrFail($id);

            // Delete associated files from storage
            foreach ($contribute->files as $file) {
                Storage::disk('public')->delete($file->file_path);
            }

            // Delete the contribution
            $contribute->delete();

            return response()->json([
                'message' => 'Contribution and associated files deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to delete contribution',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Helper to format bytes into human readable string
     */
    private function formatBytes($bytes, $precision = 1)
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= (1 << (10 * $pow));

        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}
