<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $hash
 * @property string $scope
 * @property string|null $label
 * @property array<array-key, mixed> $signature
 * @property string|null $critical_css_path
 * @property string $status
 * @property CarbonInterface|null $generated_at
 * @property CarbonInterface|null $updated_at
 */
final class FrontendCriticalCssArtifact extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $fillable = [
        'critical_css_path',
        'generated_at',
        'hash',
        'label',
        'scope',
        'signature',
        'status',
    ];

    protected $casts = [
        'generated_at' => 'datetime',
        'signature' => 'array',
    ];

    /** @return HasMany<FrontendRenderProfile, $this> */
    public function renderProfiles(): HasMany
    {
        return $this->hasMany(FrontendRenderProfile::class, 'critical_css_artifact_id');
    }
}
