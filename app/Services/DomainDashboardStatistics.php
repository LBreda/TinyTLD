<?php

namespace App\Services;

use App\Models\Domain;
use Spatie\Activitylog\Models\Activity;

class DomainDashboardStatistics
{
    /** @return array{total: int, created: int, deleted: int} */
    public function get(): array
    {
        $now = now();
        $start = $now->copy()->startOfMonth();
        $end = $now->copy()->startOfMonth()->addMonth();
        $events = Activity::query()
            ->where('subject_type', (new Domain)->getMorphClass())
            ->whereIn('event', ['created', 'deleted'])
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->get(['event']);

        return [
            'total' => Domain::count(),
            'created' => $events->where('event', 'created')->count(),
            'deleted' => $events->where('event', 'deleted')->count(),
        ];
    }
}
