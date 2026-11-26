<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import GenerationCard from '@/Components/Generations/GenerationCard.vue';
import SpendSummary from '@/Components/Generations/SpendSummary.vue';
import Spinner from '@/Components/Spinner.vue';
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

const props = defineProps({ generations: Object, summary: Object, filter: String });

const tabs = [
    { label: 'All', value: null },
    { label: 'Running', value: 'running' },
    { label: 'Succeeded', value: 'succeeded' },
    { label: 'Failed', value: 'failed' },
];

// Live status: refresh every 3s while anything is still running (on this page or in another filter).
const hasRunning = computed(
    () => props.summary.running > 0 || props.generations.data.some((generation) => !generation.is_final),
);
const { start, stop } = usePoll(3000, { only: ['generations', 'summary', 'balance'] }, { autoStart: false });
watch(hasRunning, (running) => (running ? start() : stop()), { immediate: true });
</script>

<template>
    <Head title="History" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-900">History</h2>
                    <p class="mt-1 text-sm text-gray-500">Every generation with its estimate and what you were actually charged.</p>
                </div>
                <span
                    v-if="hasRunning"
                    class="inline-flex items-center gap-2 rounded-full bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-700"
                    role="status"
                    title="Refreshing every 3 seconds while generations are running"
                >
                    <Spinner class="h-4 w-4" />
                    {{ summary.running }} running
                    <span class="sr-only">, updating live</span>
                </span>
            </div>
        </template>

        <div class="mx-auto max-w-6xl px-4 py-8 sm:px-6 lg:px-8">
            <SpendSummary :summary="summary" class="mb-8" />

            <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
                <nav class="inline-flex rounded-lg border border-gray-200 bg-white p-1 text-sm shadow-sm" aria-label="Filter generations">
                    <Link
                        v-for="tab in tabs"
                        :key="tab.label"
                        :href="route('generations.index', tab.value ? { status: tab.value } : {})"
                        class="rounded-md px-3 py-1.5 font-medium transition"
                        :class="filter === tab.value ? 'bg-gray-900 text-white' : 'text-gray-600 hover:bg-gray-100'"
                        preserve-scroll
                    >
                        {{ tab.label }}
                    </Link>
                </nav>
                <Link
                    :href="route('generations.create')"
                    class="rounded-lg bg-gradient-to-r from-indigo-600 to-purple-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:from-indigo-500 hover:to-purple-500"
                >
                    + New image
                </Link>
            </div>

            <div v-if="generations.data.length === 0" class="rounded-xl border border-dashed border-gray-300 bg-white p-12 text-center">
                <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-indigo-50 text-indigo-500">
                    <svg class="h-6 w-6" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path fill-rule="evenodd" d="M1 5.25A2.25 2.25 0 013.25 3h13.5A2.25 2.25 0 0119 5.25v9.5A2.25 2.25 0 0116.75 17H3.25A2.25 2.25 0 011 14.75v-9.5zm1.5 5.81v3.69c0 .414.336.75.75.75h13.5a.75.75 0 00.75-.75v-2.69l-2.22-2.219a.75.75 0 00-1.06 0l-1.91 1.909.47.47a.75.75 0 11-1.06 1.06L6.53 8.091a.75.75 0 00-1.06 0l-2.97 2.97z" clip-rule="evenodd" />
                    </svg>
                </div>
                <p class="mt-4 font-medium text-gray-900">{{ filter ? `No ${filter} generations` : 'No generations yet' }}</p>
                <p class="mt-1 text-sm text-gray-500">{{ filter ? 'Try another filter.' : 'Your images and their costs will appear here.' }}</p>
                <Link v-if="!filter" :href="route('generations.create')" class="mt-4 inline-block text-sm font-semibold text-indigo-600 hover:underline">
                    Generate your first image →
                </Link>
            </div>

            <ul v-else class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                <li v-for="generation in generations.data" :key="generation.id">
                    <GenerationCard :generation="generation" />
                </li>
            </ul>

            <nav v-if="generations.prev_page_url || generations.next_page_url" class="mt-8 flex items-center justify-between text-sm">
                <Link v-if="generations.prev_page_url" :href="generations.prev_page_url" class="rounded-lg border border-gray-200 bg-white px-3 py-1.5 font-medium text-gray-700 hover:bg-gray-50" preserve-scroll>← Newer</Link>
                <span v-else />
                <span class="text-gray-500">Page {{ generations.current_page }}</span>
                <Link v-if="generations.next_page_url" :href="generations.next_page_url" class="rounded-lg border border-gray-200 bg-white px-3 py-1.5 font-medium text-gray-700 hover:bg-gray-50" preserve-scroll>Older →</Link>
                <span v-else />
            </nav>
        </div>
    </AuthenticatedLayout>
</template>
