<script setup>
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import { Link } from '@inertiajs/vue3';
</script>

<template>
    <div class="flex min-h-screen flex-col items-center bg-gradient-to-br from-indigo-50 via-white to-purple-50 px-4 pt-10 sm:justify-center sm:pt-0">
        <Link href="/" class="flex flex-col items-center gap-3">
            <ApplicationLogo class="h-14 w-14 drop-shadow-sm" />
            <span class="text-2xl font-semibold tracking-tight text-gray-900">Pixelforge <span class="font-normal text-gray-400">Studio</span></span>
        </Link>
        <p class="mt-2 text-center text-sm text-gray-500">Generate images. See the price before you pay. Pay only for what succeeds.</p>

        <div class="mt-8 w-full overflow-hidden rounded-xl border border-gray-100 bg-white px-6 py-6 shadow-lg shadow-indigo-100/50 sm:max-w-md">
            <slot />
        </div>
    </div>
</template>
