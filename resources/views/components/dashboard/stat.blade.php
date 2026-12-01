@props(['label', 'value'])

<div class="rounded-xl border border-neutral-200 p-6 dark:border-neutral-700">
    <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $label }}</p>
    <p class="mt-3 text-3xl font-semibold">{{ number_format($value) }}</p>
</div>