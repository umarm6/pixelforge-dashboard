<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import Spinner from '@/Components/Spinner.vue';
import CostEstimate from '@/Components/Generations/CostEstimate.vue';
import { Head, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({
    sizes: Array,
    qualities: Array,
    maxPromptCharacters: Number,
    maxReferenceImages: Number,
});

// Presentation only: labels and little aspect-ratio boxes for each option.
const sizeInfo = {
    '1024x1024': { label: 'Square', box: 'h-6 w-6' },
    '1536x1024': { label: 'Landscape', box: 'h-5 w-7' },
    '1024x1536': { label: 'Portrait', box: 'h-7 w-5' },
};
const qualityInfo = {
    low: 'Fast draft',
    medium: 'Balanced',
    high: 'Most detail',
};
const testKeywords = [
    { keyword: '[succeed]', hint: 'never fails at random' },
    { keyword: '[fail]', hint: 'fails after being accepted' },
    { keyword: '[slow]', hint: 'takes 60–90 seconds' },
    { keyword: '[duplicate]', hint: 'every webhook sent twice' },
    { keyword: '[blocked]', hint: 'rejected by content policy' },
    { keyword: '[overloaded]', hint: 'API returns 503' },
];

const form = useForm({
    prompt: '',
    size: props.sizes[0],
    quality: 'medium',
    reference_images: [],
});

const hasKeyword = (keyword) => form.prompt.toLowerCase().includes(keyword);
function toggleKeyword(keyword) {
    form.prompt = hasKeyword(keyword)
        ? form.prompt.replace(new RegExp(`\\s*${keyword.replace(/[[\]]/g, '\\$&')}`, 'i'), '').trim()
        : `${form.prompt.trim()} ${keyword}`.trim();
}

const addReference = () => form.reference_images.push('');
const removeReference = (index) => form.reference_images.splice(index, 1);
const brokenPreviews = ref({});

// Live estimate: ask the server (all money math stays in PHP), debounced while typing.
const estimate = ref(null);
const estimateState = ref('loading'); // loading | ready | invalid | error
let timer = null;
let latestRequest = 0;

function refreshEstimate() {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        const requestId = ++latestRequest;
        estimateState.value = 'loading';
        try {
            const { data } = await axios.post(route('generations.estimate'), form.data());
            if (requestId !== latestRequest) return; // a newer request is in flight
            estimate.value = data;
            estimateState.value = 'ready';
        } catch (error) {
            if (requestId !== latestRequest) return;
            estimateState.value = error.response?.status === 422 ? 'invalid' : 'error';
        }
    }, 250);
}

watch(() => [form.prompt, form.size, form.quality, ...form.reference_images], refreshEstimate, { immediate: true });
onBeforeUnmount(() => clearTimeout(timer));

function submit() {
    form.post(route('generations.store'), { preserveScroll: true });
}

const optionClass = (selected) =>
    selected
        ? 'border-indigo-600 bg-indigo-50 text-indigo-700 ring-1 ring-indigo-600'
        : 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 hover:bg-gray-50';
</script>

<template>
    <Head title="Generate" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-900">Generate an image</h2>
            <p class="mt-1 text-sm text-gray-500">Describe it, pick a size and quality, and see the price before you submit.</p>
        </template>

        <div class="py-8">
            <form class="mx-auto grid max-w-6xl items-start gap-6 px-4 sm:px-6 lg:grid-cols-3 lg:px-8" @submit.prevent="submit">
                <div class="space-y-6 lg:col-span-2">
                    <!-- Prompt -->
                    <section class="rounded-xl border border-gray-100 bg-white p-6 shadow-sm">
                        <label for="prompt" class="block text-sm font-semibold text-gray-900">Prompt</label>
                        <textarea
                            id="prompt"
                            v-model="form.prompt"
                            rows="5"
                            :maxlength="maxPromptCharacters"
                            class="mt-2 block w-full resize-y rounded-lg border-gray-200 text-gray-900 shadow-sm placeholder:text-gray-400 focus:border-indigo-500 focus:ring-indigo-500"
                            placeholder="A lighthouse on a cliff at dawn, oil painting"
                            required
                        />
                        <div class="mt-2 flex items-center justify-between text-xs text-gray-500">
                            <span>Prompt tokens ≈ characters ÷ 4</span>
                            <span :class="{ 'text-amber-600': [...form.prompt].length > maxPromptCharacters * 0.9 }">
                                {{ [...form.prompt].length.toLocaleString() }} / {{ maxPromptCharacters.toLocaleString() }}
                            </span>
                        </div>
                        <InputError class="mt-2" :message="form.errors.prompt" />

                        <div class="mt-4">
                            <p class="text-xs font-medium text-gray-500">Test behaviours (click to add to the prompt)</p>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <button
                                    v-for="item in testKeywords"
                                    :key="item.keyword"
                                    type="button"
                                    class="rounded-full border px-2.5 py-1 font-mono text-xs transition"
                                    :class="hasKeyword(item.keyword) ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-200 bg-gray-50 text-gray-600 hover:bg-gray-100'"
                                    :title="item.hint"
                                    @click="toggleKeyword(item.keyword)"
                                >
                                    {{ item.keyword }}
                                </button>
                            </div>
                        </div>
                    </section>

                    <!-- Size + quality -->
                    <section class="grid gap-6 rounded-xl border border-gray-100 bg-white p-6 shadow-sm sm:grid-cols-2">
                        <fieldset>
                            <legend class="text-sm font-semibold text-gray-900">Size</legend>
                            <div class="mt-3 grid grid-cols-3 gap-2">
                                <label
                                    v-for="size in sizes"
                                    :key="size"
                                    class="flex cursor-pointer flex-col items-center gap-2 rounded-lg border p-3 text-center transition"
                                    :class="optionClass(form.size === size)"
                                >
                                    <input v-model="form.size" type="radio" class="sr-only" :value="size" />
                                    <span class="flex h-8 items-center">
                                        <span class="rounded-sm border-2 border-current" :class="sizeInfo[size]?.box" />
                                    </span>
                                    <span class="text-xs font-medium">{{ sizeInfo[size]?.label ?? size }}</span>
                                    <span class="text-[10px] text-gray-400">{{ size }}</span>
                                </label>
                            </div>
                            <InputError class="mt-2" :message="form.errors.size" />
                        </fieldset>

                        <fieldset>
                            <legend class="text-sm font-semibold text-gray-900">Quality</legend>
                            <div class="mt-3 grid grid-cols-3 gap-2">
                                <label
                                    v-for="quality in qualities"
                                    :key="quality"
                                    class="flex cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border p-3 text-center transition"
                                    :class="optionClass(form.quality === quality)"
                                >
                                    <input v-model="form.quality" type="radio" class="sr-only" :value="quality" />
                                    <span class="text-sm font-medium capitalize">{{ quality }}</span>
                                    <span class="text-[11px] text-gray-500">{{ qualityInfo[quality] }}</span>
                                </label>
                            </div>
                            <InputError class="mt-2" :message="form.errors.quality" />
                        </fieldset>
                    </section>

                    <!-- Reference images -->
                    <section class="rounded-xl border border-gray-100 bg-white p-6 shadow-sm">
                        <div class="flex items-center justify-between">
                            <div>
                                <h3 class="text-sm font-semibold text-gray-900">Reference images <span class="font-normal text-gray-400">(optional)</span></h3>
                                <p class="text-xs text-gray-500">Public http(s) URLs · 765 tokens each · up to {{ maxReferenceImages }}</p>
                            </div>
                            <button
                                v-if="form.reference_images.length < maxReferenceImages"
                                type="button"
                                class="rounded-lg border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50"
                                @click="addReference"
                            >
                                + Add URL
                            </button>
                        </div>

                        <div v-if="form.reference_images.length" class="mt-4 space-y-3">
                            <div v-for="(url, index) in form.reference_images" :key="index">
                                <div class="flex items-center gap-3">
                                    <div class="flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-md bg-gray-100 text-gray-300">
                                        <img
                                            v-if="url && !brokenPreviews[url]"
                                            :src="url"
                                            alt=""
                                            class="h-full w-full object-cover"
                                            @error="brokenPreviews[url] = true"
                                        />
                                        <svg v-else class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                            <path fill-rule="evenodd" d="M1 5.25A2.25 2.25 0 013.25 3h13.5A2.25 2.25 0 0119 5.25v9.5A2.25 2.25 0 0116.75 17H3.25A2.25 2.25 0 011 14.75v-9.5zm1.5 5.81v3.69c0 .414.336.75.75.75h13.5a.75.75 0 00.75-.75v-2.69l-2.22-2.219a.75.75 0 00-1.06 0l-1.91 1.909.47.47a.75.75 0 11-1.06 1.06L6.53 8.091a.75.75 0 00-1.06 0l-2.97 2.97z" clip-rule="evenodd" />
                                        </svg>
                                    </div>
                                    <input
                                        v-model="form.reference_images[index]"
                                        type="url"
                                        class="block w-full rounded-lg border-gray-200 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        :placeholder="`https://example.com/reference-${index + 1}.png`"
                                    />
                                    <button
                                        type="button"
                                        class="rounded-md p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-600"
                                        :aria-label="`Remove reference image ${index + 1}`"
                                        @click="removeReference(index)"
                                    >
                                        ✕
                                    </button>
                                </div>
                                <InputError class="mt-1 ps-[52px]" :message="form.errors[`reference_images.${index}`]" />
                            </div>
                        </div>
                        <InputError class="mt-2" :message="form.errors.reference_images" />
                    </section>
                </div>

                <!-- Price + submit, stays visible while scrolling -->
                <aside class="space-y-4 lg:sticky lg:top-6">
                    <CostEstimate :estimate="estimate" :state="estimateState" />

                    <div v-if="form.errors.credits" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                        {{ form.errors.credits }}
                    </div>

                    <button
                        type="submit"
                        class="flex w-full items-center justify-center gap-2 rounded-xl bg-gradient-to-r from-indigo-600 to-purple-600 px-4 py-3 text-sm font-semibold text-white shadow-md shadow-indigo-200 transition hover:from-indigo-500 hover:to-purple-500 disabled:cursor-not-allowed disabled:opacity-50 disabled:shadow-none"
                        :disabled="form.processing || !form.prompt.trim() || (estimate && !estimate.can_afford)"
                    >
                        <Spinner v-if="form.processing" class="h-4 w-4" />
                        {{ form.processing ? 'Submitting…' : 'Generate image' }}
                    </button>
                    <p v-if="estimate && !estimate.can_afford" class="text-center text-sm text-red-600">
                        Not enough credits for the maximum charge. Use “Buy $5” in the top bar.
                    </p>
                </aside>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
