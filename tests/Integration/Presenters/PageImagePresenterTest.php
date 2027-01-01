<?php

declare(strict_types=1);

namespace Tests\Integration\Presenters;

use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PageImagePresenterTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function page_model_no_longer_owns_has_image_method(): void
    {
        $this->assertFalse(
            method_exists(Page::class, 'hasImage'),
            'hasImage() must not exist on Page model (TD-043).'
        );
    }

    #[Test]
    public function page_model_no_longer_owns_heading_image_srcset_attribute(): void
    {
        $this->assertFalse(
            method_exists(Page::class, 'getHeadingImageSrcsetAttribute'),
            'getHeadingImageSrcsetAttribute() must not exist on Page model — it was moved to PageImagePresenter (TD-043).'
        );
    }
}
