<?php

namespace App;

use App\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Venturecraft\Revisionable\RevisionableTrait;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Eloquent Model: 'Affiliation'
 */
class Affiliation extends Model
{
    use SoftDeletes;
    use RevisionableTrait;

    protected $revisionCreationsEnabled = true;
    
    protected $fillable = [
        'clingen_id',
        'name',
        'short_name',
        'affiliation_type_id',
        'parent_id'
    ];

    protected $with = [
        'type'
    ];

    public function type(): BelongsTo
    {
        return $this->belongsTo(AffiliationType::class, 'affiliation_type_id');
    }

    public function expertPanel()
    {
        return $this->hasOne(ExpertPanel::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Affiliation::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Affiliation::class, 'parent_id', 'id');
    }

    public static function findByClingenId($clingenId)
    {
        return static::where('clingen_id', $clingenId)->first();
    }
}
