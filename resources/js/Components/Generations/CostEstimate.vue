<script setup>
import Spinner from '@/Components/Spinner.vue';

defineProps({
    estimate: Object,
    state: String, // loading | ready | invalid | error
});
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-gray-100 bg-white shadow-sm" aria-live="polite">
        <div class="bg-gradient-to-br from-indigo-600 to-purple-600 p-5 text-white">
            <div class="flex items-center justify-between">
                <h3 class="text-xs font-medium uppercase tracking-wider text-indigo-100">Estimated price</h3>
                <Spinner v-if="state === 'loading'" class="h-4 w-4 text-indigo-100" />
            </div>

            <template v-if="estimate">
                <p class="mt-2 text-3xl font-semibold tracking-tight" :class="{ 'opacity-60': state !== 'ready' }" data-test="expected-charge">
                    ~{{ estimate.expected_charge }}
                </p>
                <p class="mt-1 text-sm text-indigo-100" :class="{ 'opacity-60': state !== 'ready' }">
                    Never more than <span class="font-semibold text-white" data-test="max-charge">{{ estimate.max_charge }}</span>
                </p>
            </template>
            <p v-else-if="state === 'loading'" class="mt-2 text-sm text-indigo-100">Calculating…</p>
        </div>

        <div class="p-5">
            <p v-if="state === 'invalid'" class="mb-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">Fix the highlighted fields to update the price.</p>
            <p v-if="state === 'error'" class="mb-3 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">Couldn't load prices right now. Please try again in a moment.</p>

            <dl v-if="estimate" class="space-y-2 text-sm">
                <div class="flex justify-between">
                    <dt class="text-gray-500">Prompt tokens</dt>
                    <dd class="text-gray-900">~{{ estimate.tokens.input_text.estimate }} <span class="text-xs text-gray-400">(≤ {{ estimate.tokens.input_text.max }})</span></dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-gray-500">Reference images</dt>
                    <dd class="text-gray-900">{{ estimate.tokens.input_image.toLocaleString() }} <span class="text-xs text-gray-400">exact</span></dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-gray-500">Output</dt>
                    <dd class="text-gray-900">{{ estimate.tokens.output.toLocaleString() }} <span class="text-xs text-gray-400">exact</span></dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-gray-500">Reasoning</dt>
                    <dd class="text-gray-900">~{{ estimate.tokens.reasoning.expected.toLocaleString() }} <span class="text-xs text-gray-400">(≤ {{ estimate.tokens.reasoning.max.toLocaleString() }})</span></dd>
                </div>
            </dl>

            <ul class="mt-4 space-y-1.5 border-t border-gray-100 pt-4 text-xs text-gray-500">
                <li class="flex gap-2"><span class="text-indigo-500">•</span> You pay the actual cost (Pixelforge price + 25%), known when the image is ready.</li>
                <li class="flex gap-2"><span class="text-indigo-500">•</span> The maximum is set aside from your balance while it runs.</li>
                <li class="flex gap-2"><span class="text-green-600">•</span> Failed generations are free.</li>
            </ul>
        </div>
    </div>
</template>
