<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Contribute extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'title',
        'organization',
        'agency',
        'contact_number',
        'request_type',
        'message',
        'file_path',
        'status',
        'chart_type',
        'map_icon',
        'map_color',
        'map_header',
        'approvals',
    ];

    protected $casts = [
        'approvals' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class, 'category_contribute');
    }

    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'contribute_tag');
    }

    /**
     * Get all files associated with this contribution
     */
    public function files()
    {
        return $this->hasMany(ContributeFile::class);
    }
}