<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ContributeFile extends Model
{
    use HasFactory;

    protected $fillable = [
        'contribute_id',
        'file_path',
        'file_url',
        'original_name',
        'file_type',
        'file_size',
    ];

    protected $casts = [
        'file_size' => 'integer',
    ];

    /**
     * Get the contribution that owns the file
     */
    public function contribute()
    {
        return $this->belongsTo(Contribute::class);
    }

    /**
     * Get formatted file size
     */
    public function getFormattedSizeAttribute()
    {
        $bytes = (int) ($this->file_size ?? 0);
        if ($bytes <= 0) return '0 Bytes';
        
        $units = ['Bytes', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $i = floor(log($bytes, 1024));
        
        // Ensure index is within units array
        $i = min((int)$i, count($units) - 1);
        
        return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
    }
}