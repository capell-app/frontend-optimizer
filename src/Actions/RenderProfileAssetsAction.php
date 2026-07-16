<?php

declare(strict_types=1);

namespace Capell\FrontendOptimizer\Actions;

use Capell\FrontendOptimizer\Models\FrontendRenderProfile;
use Capell\FrontendOptimizer\Support\RenderProfileAssetRenderer;
use Illuminate\Support\HtmlString;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static HtmlString run(FrontendRenderProfile $profile)
 */
class RenderProfileAssetsAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly RenderProfileAssetRenderer $renderer) {}

    public function handle(FrontendRenderProfile $profile): HtmlString
    {
        return $this->renderer->render($profile);
    }
}
