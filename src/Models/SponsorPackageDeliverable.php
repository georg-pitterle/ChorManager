<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Eine Leistung des Sponsors, die ein Paket vorsieht - die Vorlage, aus der
 * neue Vereinbarungen ihre Liste übernehmen.
 */
class SponsorPackageDeliverable extends Model
{
    protected $table = 'sponsor_package_deliverables';
    public $timestamps = false;

    protected $fillable = [
        'package_id',
        'description',
        'sort_order',
    ];

    /** @return BelongsTo<SponsorPackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(SponsorPackage::class, 'package_id');
    }
}
