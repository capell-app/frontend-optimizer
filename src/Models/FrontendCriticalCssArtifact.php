<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Models;

use Capell\Core\Concerns\HasCapellTable;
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
 * @property int $generation_attempts
 * @property string|null $recovery_generator_fingerprint
 * @property CarbonInterface|null $last_generation_attempt_at
 * @property CarbonInterface|null $next_generation_attempt_at
 * @property CarbonInterface|null $generated_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
final class FrontendCriticalCssArtifact extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $fillable = [
        'critical_css_path',
        'generated_at',
        'generation_attempts',
        'hash',
        'label',
        'last_generation_attempt_at',
        'next_generation_attempt_at',
        'recovery_generator_fingerprint',
        'scope',
        'signature',
        'status',
    ];

    protected $casts = [
        'generated_at' => 'datetime',
        'generation_attempts' => 'integer',
        'last_generation_attempt_at' => 'datetime',
        'next_generation_attempt_at' => 'datetime',
        'signature' => 'array',
    ];

    /** @return HasMany<FrontendRenderProfile, $this> */
    public function renderProfiles(): HasMany
    {
        return $this->hasMany(FrontendRenderProfile::class, 'critical_css_artifact_id');
    }

    /**
     * The page URLs one generation captures.
     *
     * @return list<string>
     */
    public function coverageUrls(): array
    {
        $urls = $this->signature['urls'] ?? [];

        if (! is_array($urls)) {
            return [];
        }

        return array_values(array_filter($urls, static fn (mixed $url): bool => is_string($url) && $url !== ''));
    }
}
