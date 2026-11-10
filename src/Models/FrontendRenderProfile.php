<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Models;

use Capell\Core\Concerns\HasCapellTable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $critical_css_artifact_id
 * @property string $hash
 * @property string $scope
 * @property string|null $label
 * @property array<array-key, mixed> $signature
 * @property array<array-key, mixed>|null $manifest
 * @property string|null $critical_css_path
 * @property string $status
 * @property CarbonInterface|null $last_selected_at
 * @property string|null $selection_key
 */
class FrontendRenderProfile extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $fillable = [
        'critical_css_artifact_id',
        'critical_css_path',
        'generated_at',
        'hash',
        'label',
        'last_selected_at',
        'manifest',
        'scope',
        'selection_key',
        'signature',
        'status',
    ];

    protected $casts = [
        'generated_at' => 'datetime',
        'last_selected_at' => 'datetime',
        'manifest' => 'array',
        'signature' => 'array',
    ];

    /** @return BelongsTo<FrontendCriticalCssArtifact, $this> */
    public function criticalCssArtifact(): BelongsTo
    {
        return $this->belongsTo(FrontendCriticalCssArtifact::class, 'critical_css_artifact_id');
    }

    /**
     * @return HasMany<FrontendOptimizationRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(FrontendOptimizationRun::class, 'render_profile_id');
    }
}
