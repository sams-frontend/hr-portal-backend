<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Policy extends Model
{
    protected $fillable = ['title', 'description', 'is_highlighted', 'file_path', 'file_name', 'updated_by'];

    protected function casts(): array
    {
        return ['is_highlighted' => 'boolean'];
    }
}
