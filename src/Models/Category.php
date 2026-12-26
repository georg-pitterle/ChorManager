<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Category extends Model
{
    protected $table = 'repertoire_categories';
    public $timestamps = false;

    protected $fillable = [
        'name',
        'sort_order',
    ];

    /** @return BelongsToMany<Song, $this> */
    public function songs(): BelongsToMany
    {
        return $this->belongsToMany(Song::class, 'song_category_assignments', 'repertoire_category_id', 'song_id');
    }
}
