<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    protected $fillable = ['name', 'folder', 'notes'];

    public function sites(): HasMany
    {
        return $this->hasMany(Site::class)->orderBy('domain');
    }
}
