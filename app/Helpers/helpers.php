<?php

use App\Services\Reporting\DateRangeService;
use Carbon\Carbon;

if (function_exists('getCarbonInstancesFromDateString') === false) {
    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    function getCarbonInstancesFromDateString(?string $dateString): array
    {
        return app(DateRangeService::class)->getCarbonInstancesFromDateString($dateString);
    }
}

if (function_exists('getDateRangeLabel') === false) {
    function getDateRangeLabel(float | int $diff): string
    {
        return app(DateRangeService::class)->getDateRangeLabel($diff);
    }
}
