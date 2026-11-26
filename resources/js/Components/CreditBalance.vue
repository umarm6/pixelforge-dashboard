<script setup>
import Spinner from '@/Components/Spinner.vue';
import { router, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';

const page = usePage();
const buying = ref(false);

function buyCredits() {
    router.post(route('credits.purchase'), {}, {
        preserveScroll: true,
        onStart: () => (buying.value = true),
        onFinish: () => (buying.value = false),
    });
}
</script>

<template>
    <div class="flex items-center gap-2 text-sm">
        <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-3 py-1 text-gray-600">
            <svg class="h-4 w-4 text-gray-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path d="M1 4.25A2.25 2.25 0 013.25 2h13.5A2.25 2.25 0 0119 4.25v.5H1v-.5zM1 6.25h18v9.5A2.25 2.25 0 0116.75 18H3.25A2.25 2.25 0 011 15.75v-9.5zM13 11a1 1 0 100 2h2a1 1 0 100-2h-2z" />
            </svg>
            <span class="font-semibold text-gray-900" data-test="balance">{{ page.props.balance }}</span>
        </span>
        <button
            type="button"
            class="inline-flex items-center gap-1.5 rounded-full bg-indigo-600 px-3 py-1 font-medium text-white shadow-sm transition hover:bg-indigo-500 disabled:opacity-60"
            :disabled="buying"
            title="Demo only: no payment is taken"
            @click="buyCredits"
        >
            <Spinner v-if="buying" class="h-3.5 w-3.5" />
            <span v-else aria-hidden="true">+</span>
            Buy $5
        </button>
    </div>
</template>
