<template>
    <!-- Pixelforge mark: a 2x2 pixel grid with one "forged" (accent) pixel. -->
    <svg viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
        <defs>
            <linearGradient id="pf-logo" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" stop-color="#6366f1" />
                <stop offset="1" stop-color="#a855f7" />
            </linearGradient>
        </defs>
        <rect width="32" height="32" rx="8" fill="url(#pf-logo)" />
        <rect x="8" y="8" width="7" height="7" rx="1.5" fill="#fff" />
        <rect x="17" y="8" width="7" height="7" rx="1.5" fill="#fff" opacity=".55" />
        <rect x="8" y="17" width="7" height="7" rx="1.5" fill="#fff" opacity=".55" />
        <rect x="17" y="17" width="7" height="7" rx="1.5" fill="#fde68a" />
    </svg>
</template>
