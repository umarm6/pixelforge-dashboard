<script setup>
defineProps({ status: String });

const styles = {
    queued: 'bg-white/90 text-gray-700 ring-gray-200',
    processing: 'bg-indigo-600 text-white ring-indigo-600',
    succeeded: 'bg-green-600 text-white ring-green-600',
    failed: 'bg-red-600 text-white ring-red-600',
};
</script>

<template>
    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium capitalize ring-1" :class="styles[status]">
        <span v-if="status === 'queued' || status === 'processing'" class="h-1.5 w-1.5 animate-pulse rounded-full bg-current" />
        {{ status }}
    </span>
</template>
