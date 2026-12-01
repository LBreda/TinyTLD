<x-layouts::app :title="__('navigation.dashboard')">
    <div class="flex w-full flex-col gap-4">
        @if (auth()->user()->isAdmin())
            @php($statistics = app(\App\Services\DomainDashboardStatistics::class)->get())
            <div class="grid gap-4 md:grid-cols-3">
                <x-dashboard.stat :label="__('dashboard_stats.total')" :value="$statistics['total']" />
                <x-dashboard.stat :label="__('dashboard_stats.created')" :value="$statistics['created']" />
                <x-dashboard.stat :label="__('dashboard_stats.deleted')" :value="$statistics['deleted']" />
            </div>
            <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('dashboard_stats.events_note') }}</p>
        @else
            <p>{{ __('dashboard_stats.admin_only') }}</p>
        @endif
    </div>
</x-layouts::app>
