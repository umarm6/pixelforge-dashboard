<script setup>
defineProps({ summary: Object });

const number = (value) => value.toLocaleString();
</script>

<template>
    <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-5">
        <div class="rounded-xl border border-gray-100 bg-white p-4 shadow-sm">
            <div class="flex items-center gap-2 text-xs text-gray-500">
                <span class="flex h-6 w-6 items-center justify-center rounded-md bg-indigo-50 text-indigo-600">$</span>
                Charged today (UTC)
            </div>
            <p class="mt-2 text-xl font-semibold text-gray-900" data-test="charged-today">{{ summary.charged_today }}</p>
        </div>
        <div class="rounded-xl border border-gray-100 bg-white p-4 shadow-sm">
            <div class="flex items-center gap-2 text-xs text-gray-500">
                <span class="flex h-6 w-6 items-center justify-center rounded-md bg-purple-50 text-purple-600">30</span>
                Charged, last 30 days
            </div>
            <p class="mt-2 text-xl font-semibold text-gray-900">{{ summary.charged_30_days }}</p>
        </div>
        <div class="rounded-xl border border-gray-100 bg-white p-4 shadow-sm">
            <div class="flex items-center gap-2 text-xs text-gray-500">
                <span class="flex h-6 w-6 items-center justify-center rounded-md bg-green-50 text-green-600">✓</span>
                Images, last 30 days
            </div>
            <p class="mt-2 text-xl font-semibold text-gray-900">{{ summary.succeeded_30_days }}</p>
            <p v-if="summary.failed_30_days" class="text-xs text-gray-500">+ {{ summary.failed_30_days }} failed (free)</p>
        </div>
        <div class="rounded-xl border border-gray-100 bg-white p-4 shadow-sm">
            <div class="flex items-center gap-2 text-xs text-gray-500">
                <span class="flex h-6 w-6 items-center justify-center rounded-md bg-amber-50 text-amber-600">#</span>
                Tokens, last 30 days
            </div>
            <p class="mt-2 text-xl font-semibold text-gray-900" data-test="tokens-total">{{ number(summary.tokens_30_days.total) }}</p>
            <p class="text-[11px] leading-snug text-gray-500">
                text {{ number(summary.tokens_30_days.input_text) }} · image {{ number(summary.tokens_30_days.input_image) }} ·
                output {{ number(summary.tokens_30_days.output) }} · reasoning {{ number(summary.tokens_30_days.reasoning) }}
            </p>
        </div>
        <div class="rounded-xl border border-gray-100 bg-white p-4 shadow-sm">
            <div class="flex items-center gap-2 text-xs text-gray-500">
                <span class="flex h-6 w-6 items-center justify-center rounded-md bg-sky-50 text-sky-600">⏳</span>
                Reserved for running
            </div>
            <p class="mt-2 text-xl font-semibold text-gray-900">{{ summary.reserved }}</p>
            <p class="text-xs text-gray-500">{{ summary.running }} in progress · only the actual cost is kept</p>
        </div>
    </div>
</template>
