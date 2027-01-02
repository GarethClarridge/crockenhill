<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Models\Page;
use App\Services\Public\PageImageCacheService;

class PageImagePresenter
{
    public function __construct(
        private readonly PageImageCacheService $pageImageCacheService,
    ) {}

    public function headingImageSmallUrl(Page $page): ?string
    {
        return $this->pageImageCacheService->get($page)['small'];
    }
}
