<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { reactive } from 'vue';

const props = defineProps({ start: String, end: String, daily: Array, perUser: Array, totals: Object });

const range = reactive({ start: props.start, end: props.end });
const apply = () => router.get(route('admin.report'), range, { preserveState: true });
</script>

<template>
    <Head title="Admin report" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-900">Spend report</h2>
        </template>

        <div class="mx-auto max-w-6xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <form class="flex flex-wrap items-end gap-3 text-sm" @submit.prevent="apply">
                <label>From (UTC) <input v-model="range.start" type="date" class="ms-1 rounded-md border-gray-300 text-sm" /></label>
                <label>To (UTC) <input v-model="range.end" type="date" class="ms-1 rounded-md border-gray-300 text-sm" /></label>
                <button class="rounded-lg bg-gray-900 px-3 py-2 font-medium text-white hover:bg-gray-700">Apply</button>
                <p class="w-full text-xs text-gray-500">
                    Succeeded generations only, grouped by the UTC day Pixelforge completed them (the same as
                    <code>GET /v1/usage</code>). Run <code>php artisan pixelforge:verify-usage</code> to check provider costs against Pixelforge.
                </p>
            </form>

            <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                <div v-for="(value, label) in { Generations: totals.generations, 'Credit spend': totals.charge, 'Provider cost': totals.provider_cost, Profit: totals.profit }" :key="label" class="rounded-xl border border-gray-100 bg-white p-4 shadow-sm">
                    <p class="text-xs text-gray-500">{{ label }}</p>
                    <p class="mt-1 text-lg font-semibold">{{ value }}</p>
                </div>
            </div>

            <section class="overflow-x-auto rounded-xl border border-gray-100 bg-white shadow-sm">
                <h3 class="px-4 pt-4 font-medium">By day</h3>
                <table class="mt-2 w-full text-left text-sm">
                    <thead class="border-b text-xs uppercase text-gray-500">
                        <tr><th class="px-4 py-2">UTC day</th><th class="px-4 py-2 text-right">Generations</th><th class="px-4 py-2 text-right">Credit spend</th><th class="px-4 py-2 text-right">Provider cost (cost_usd)</th><th class="px-4 py-2 text-right">Profit</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in daily" :key="row.date" class="border-b last:border-0">
                            <td class="px-4 py-2">{{ row.date }}</td>
                            <td class="px-4 py-2 text-right">{{ row.generations }}</td>
                            <td class="px-4 py-2 text-right">{{ row.charge }}</td>
                            <td class="px-4 py-2 text-right font-mono text-xs">{{ row.provider_cost_usd }}</td>
                            <td class="px-4 py-2 text-right">{{ row.profit }}</td>
                        </tr>
                        <tr v-if="daily.length === 0"><td colspan="5" class="px-4 py-6 text-center text-gray-500">No completed generations in this range.</td></tr>
                    </tbody>
                </table>
            </section>

            <section class="overflow-x-auto rounded-xl border border-gray-100 bg-white shadow-sm">
                <h3 class="px-4 pt-4 font-medium">By user</h3>
                <table class="mt-2 w-full text-left text-sm">
                    <thead class="border-b text-xs uppercase text-gray-500">
                        <tr><th class="px-4 py-2">User</th><th class="px-4 py-2 text-right">Generations</th><th class="px-4 py-2 text-right">Credit spend</th><th class="px-4 py-2 text-right">Provider cost</th><th class="px-4 py-2 text-right">Profit</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in perUser" :key="row.user_id" class="border-b last:border-0">
                            <td class="px-4 py-2">{{ row.name }} <span class="text-xs text-gray-500">{{ row.email }}</span></td>
                            <td class="px-4 py-2 text-right">{{ row.generations }}</td>
                            <td class="px-4 py-2 text-right">{{ row.charge }}</td>
                            <td class="px-4 py-2 text-right">{{ row.provider_cost }}</td>
                            <td class="px-4 py-2 text-right">{{ row.profit }}</td>
                        </tr>
                        <tr v-if="perUser.length === 0"><td colspan="5" class="px-4 py-6 text-center text-gray-500">No spend in this range.</td></tr>
                    </tbody>
                </table>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
