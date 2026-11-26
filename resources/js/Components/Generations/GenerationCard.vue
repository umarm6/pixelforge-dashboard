<script setup>
import StatusBadge from '@/Components/Generations/StatusBadge.vue';
import Spinner from '@/Components/Spinner.vue';

defineProps({ generation: Object });

const sizeLabels = { '1024x1024': 'Square', '1536x1024': 'Landscape', '1024x1536': 'Portrait' };

function timeAgo(iso) {
    const seconds = Math.round((Date.now() - new Date(iso).getTime()) / 1000);
    if (seconds < 60) return 'just now';
    if (seconds < 3600) return `${Math.floor(seconds / 60)} min ago`;
    if (seconds < 86400) return `${Math.floor(seconds / 3600)} h ago`;
    return new Date(iso).toLocaleDateString();
}
</script>

<template>
    <article
        class="flex h-full flex-col overflow-hidden rounded-xl border border-gray-100 bg-white shadow-sm transition hover:shadow-md"
        :data-test="`generation-${generation.status}`"
    >
        <!-- Image / state -->
        <div class="relative aspect-[4/3] bg-gray-100">
            <a v-if="generation.image_src" :href="generation.image_src" target="_blank" rel="noopener" class="group block h-full" title="Open full size">
                <img :src="generation.image_src" :alt="generation.prompt" class="h-full w-full object-contain transition group-hover:scale-[1.02]" loading="lazy" />
            </a>
            <div v-else-if="generation.status === 'failed'" class="flex h-full flex-col items-center justify-center gap-1 text-red-300">
                <svg class="h-8 w-8" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-8-5a.75.75 0 01.75.75v4.5a.75.75 0 01-1.5 0v-4.5A.75.75 0 0110 5zm0 10a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd" />
                </svg>
                <span class="text-xs text-gray-400">No image</span>
            </div>
            <div v-else-if="generation.image_expired" class="flex h-full items-center justify-center px-4 text-center text-sm text-gray-400">
                Image link expired
            </div>
            <div
                v-else
                class="flex h-full flex-col items-center justify-center gap-2 text-sm"
                :class="generation.status === 'processing' ? 'bg-gradient-to-br from-indigo-50 to-purple-50 text-indigo-600' : 'text-gray-400'"
                role="status"
            >
                <Spinner class="h-8 w-8" />
                {{ generation.status === 'processing' ? 'Generating…' : 'Waiting in queue…' }}
            </div>

            <StatusBadge :status="generation.status" class="absolute left-3 top-3 shadow-sm" />
        </div>

        <!-- Details -->
        <div class="flex flex-1 flex-col gap-3 p-4">
            <p class="line-clamp-2 break-words text-sm font-medium text-gray-900" :title="generation.prompt">{{ generation.prompt }}</p>

            <div class="flex flex-wrap gap-1.5 text-[11px] text-gray-600">
                <span class="rounded bg-gray-100 px-1.5 py-0.5">{{ sizeLabels[generation.size] ?? generation.size }} · {{ generation.size }}</span>
                <span class="rounded bg-gray-100 px-1.5 py-0.5 capitalize">{{ generation.quality }}</span>
                <span v-if="generation.reference_image_count" class="rounded bg-gray-100 px-1.5 py-0.5">{{ generation.reference_image_count }} ref</span>
                <span class="px-1 py-0.5 text-gray-400" :title="new Date(generation.created_at).toLocaleString()">{{ timeAgo(generation.created_at) }}</span>
            </div>

            <p v-if="generation.failure_reason" class="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700">{{ generation.failure_reason }}</p>

            <!-- Money -->
            <div class="mt-auto flex items-end justify-between gap-3 border-t border-gray-100 pt-3">
                <div class="text-xs text-gray-500">
                    <p>Estimated ~{{ generation.estimated_charge }}</p>
                    <p class="text-gray-400">max {{ generation.max_charge }}</p>
                </div>
                <div class="text-right">
                    <p class="text-[11px] uppercase tracking-wide text-gray-400">Charged</p>
                    <p v-if="generation.charge !== null" class="text-lg font-semibold" :class="generation.status === 'failed' ? 'text-gray-400' : 'text-gray-900'" data-test="charge">
                        {{ generation.charge }}
                    </p>
                    <p v-else class="inline-flex items-center gap-1.5 text-sm text-gray-400">
                        <Spinner class="h-3.5 w-3.5" /> Pending
                    </p>
                    <p v-if="generation.status === 'failed'" class="text-[11px] text-green-600">Failed: not charged</p>
                </div>
            </div>

            <details v-if="generation.tokens" class="group text-xs text-gray-600">
                <summary class="cursor-pointer list-none text-gray-500 hover:text-gray-700">
                    <span class="font-medium text-gray-900">{{ generation.tokens.total.toLocaleString() }}</span> tokens
                    <span class="text-gray-400 group-open:hidden">· show breakdown</span>
                </summary>
                <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1 rounded-lg bg-gray-50 p-2">
                    <dt>Prompt text</dt><dd class="text-right">{{ generation.tokens.input_text.toLocaleString() }}</dd>
                    <dt>Reference images</dt><dd class="text-right">{{ generation.tokens.input_image.toLocaleString() }}</dd>
                    <dt>Output</dt><dd class="text-right">{{ generation.tokens.output.toLocaleString() }}</dd>
                    <dt>Reasoning</dt><dd class="text-right">{{ generation.tokens.reasoning.toLocaleString() }}</dd>
                </dl>
            </details>
        </div>
    </article>
</template>
