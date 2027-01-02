<script setup>
// Background layer for the "Evidence Board" bio-link theme: a detective's cork
// board under a desk lamp. Wide pages also get case photos, a map and notes on
// both sides, tied to the officer's polaroid with red thread. All drawn in code.
import { rng } from "./shapes";

defineProps({
    // While the officer is live the lamp flickers now and then.
    live: { type: Boolean, default: false },
});

// Positions on the 1240px board; the polaroid's pin (see EvidencePolaroid) is
// at [615, 110], right below the page's top bar.
const PINS = [[168, 92], [185, 289], [197, 402], [1064, 82], [1050, 285], [1043, 412]];
const THREADS = ["M168 92Q392 135 615 110", "M615 110Q840 130 1064 82", "M185 289Q186 350 197 402", "M1050 285Q1044 352 1043 412"];

// Fingerprint ridges (deterministic)
const rand = rng(17);
const ridges = Array.from({ length: 10 }, (_, i) => {
    const r = 5 + i * 6;
    return {
        d: `M${74 - r * 0.8} ${78 + r * 0.95}C${74 - r} ${78 - r * 1.25} ${74 + r} ${78 - r * 1.25} ${74 + r * 0.8} ${78 + r * 0.95}`,
        dash: `${26 + r} ${(3 + rand() * 4).toFixed(1)}`,
    };
});
</script>

<template>
    <div class="evidence-board pointer-events-none fixed inset-0 z-0 overflow-hidden" :class="{ 'is-live': live }" aria-hidden="true">
        <div class="evidence-cork absolute inset-0" />
        <div class="evidence-lamp absolute inset-0" />
    </div>

    <!-- Scrolls with the page, so the threads stay tied to the polaroid. -->
    <div class="evidence-sides pointer-events-none absolute inset-x-0 top-0 z-0 overflow-hidden" aria-hidden="true">
        <div class="evidence-stage">
            <div class="scrap scrap-photo">
                <svg viewBox="0 0 212 150">
                    <rect width="212" height="150" fill="#111a24" />
                    <path d="M0 96h212v54H0z" fill="#1b222a" />
                    <path d="M100 96 20 150M112 96l80 54" stroke="#55606b" stroke-width="2" />
                    <path d="M0 30h34v66H0zM40 48h26v48H40zM150 22h30v74h-30zM186 44h26v52h-26z" fill="#28323d" />
                    <path d="M62 124v-22l8-4 9-19q2-4 7-4h40q5 0 7 4l9 19 8 4v22z" fill="#0a0d11" />
                    <path d="m83 96 6-14h34l6 14z" fill="#33414f" />
                    <path d="M66 104h22v7H66zM124 104h22v7h-22z" fill="#e05245" />
                    <path d="M95 110h22v8H95z" fill="#d9d4c2" />
                </svg>
                <p class="hand">Sedan hitam, Vinewood</p>
            </div>
            <div class="scrap scrap-note hand">Plat belakang dilepas. Cek kamera simpang jam 02.10!</div>
            <div class="scrap scrap-map">
                <svg viewBox="0 0 246 190">
                    <rect width="246" height="190" fill="#c9c9ad" />
                    <path d="M0 142q60-22 104 6t142-10v52H0z" fill="#8fb0b5" />
                    <g stroke="#f3efdf" fill="none">
                        <path d="M0 40h246M60 0v140M0 92q120-20 246 8M150 0l-20 146M205 0v136" stroke-width="7" />
                        <path d="M0 66h246M30 0v146M98 0v138M178 0v140M0 118h246" stroke-width="3" />
                    </g>
                    <g stroke="#a63a32" stroke-width="4" fill="none">
                        <circle cx="140" cy="84" r="25" />
                        <path d="m133 77 14 14m0-14-14 14" />
                    </g>
                </svg>
            </div>
            <div class="scrap scrap-print">
                <svg viewBox="0 0 148 150">
                    <g fill="none" stroke="#3a332b" stroke-width="2.6" stroke-linecap="round">
                        <path v-for="(r, i) in ridges" :key="i" :d="r.d" :stroke-dasharray="r.dash" />
                    </g>
                </svg>
                <p class="hand">Sidik jari, pintu kiri</p>
            </div>

            <svg class="evidence-threads" viewBox="0 0 1240 620"><path v-for="d in THREADS" :key="d" :d="d" /></svg>
            <span v-for="[x, y] in PINS" :key="`${x}-${y}`" class="evidence-pin absolute size-4 -translate-1/2" :style="{ left: `${x}px`, top: `${y}px` }" />
        </div>
    </div>
</template>

<style scoped>
/* The grain is one small tile, so phones rasterise it once. */
.evidence-cork {
    background-color: #5a3a20;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='360' height='360'%3E%3Cfilter id='a' x='0' y='0' width='100%25' height='100%25'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.42 .48' numOctaves='3' seed='8' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 .78 0 0 0 0 .5 0 0 0 0 .27 1.9 1.1 0 0 -1.25'/%3E%3C/filter%3E%3Cfilter id='b' x='0' y='0' width='100%25' height='100%25'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.2 .26' numOctaves='2' seed='21' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 .1 0 0 0 0 .05 0 0 0 0 .02 0 7 0 0 -4.5'/%3E%3C/filter%3E%3Crect width='360' height='360' filter='url(%23a)' opacity='.42'/%3E%3Crect width='360' height='360' filter='url(%23b)' opacity='.55'/%3E%3C/svg%3E");
}
.evidence-lamp {
    background:
        radial-gradient(ellipse 75% 62% at 50% 20%, rgb(255 205 130 / 0.2), transparent 60%),
        radial-gradient(ellipse 95% 85% at 50% 28%, transparent 25%, rgb(12 6 2 / 0.82) 100%);
}

/* Container query, not a media query: the settings preview is a narrow box on a wide screen. */
.evidence-sides {
    height: 640px;
    container-type: inline-size;
}
.evidence-stage {
    display: none;
    position: absolute;
    left: 50%;
    top: 0;
    width: 1240px;
    height: 620px;
    transform: translateX(-50%);
}
@container (min-width: 1160px) {
    .evidence-stage {
        display: block;
    }
}

.scrap {
    position: absolute;
    overflow: hidden;
    background: #efe6d0;
    color: #2a2017;
    font-size: 15px;
    line-height: 1.45;
    box-shadow:
        0 1px 1px rgb(0 0 0 / 0.3),
        0 10px 18px rgb(0 0 0 / 0.42);
}
.scrap svg {
    display: block;
    width: 100%;
}
.scrap p {
    padding-top: 6px;
    text-align: center;
}
.hand {
    font-family: "Segoe Print", "Bradley Hand", cursive;
}
.scrap-photo {
    left: 60px;
    top: 90px;
    width: 232px;
    height: 200px;
    padding: 10px;
    transform: rotate(-5deg);
}
.scrap-note {
    left: 96px;
    top: 400px;
    width: 194px;
    height: 150px;
    padding: 24px 17px;
    background: #f2cf5b;
    transform: rotate(3deg);
}
.scrap-map {
    left: 926px;
    top: 80px;
    width: 262px;
    height: 206px;
    padding: 8px;
    background: #d8d3bd;
    transform: rotate(4deg);
}
.scrap-print {
    left: 964px;
    top: 410px;
    width: 172px;
    height: 208px;
    padding: 12px;
    font-size: 13px;
    transform: rotate(-4deg);
}
.evidence-threads {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    filter: drop-shadow(0 4px 2px rgb(0 0 0 / 0.5));
}
.evidence-threads path {
    fill: none;
    stroke: #a63a32;
    stroke-width: 2.2;
}

@media (prefers-reduced-motion: no-preference) {
    .is-live .evidence-lamp {
        animation: evidence-flicker 6s infinite;
    }
}
@keyframes evidence-flicker {
    0%,
    92%,
    96%,
    100% {
        opacity: 1;
    }
    94% {
        opacity: 0.9;
    }
}
</style>
