<script setup>
// One bio-link as a numbered manila evidence tag ("Evidence Board" theme). The
// red thread runs from tag to tag through the punched holes.
import { ArrowUpRight, Coins } from "@lucide/vue";
import PlatformIcon from "@/Components/BioLink/PlatformIcon.vue";

defineProps({
    link: { type: Object, required: true },
    number: { type: Number, required: true },
    // Support/donation links use the theme's highlight colour.
    highlight: { type: Boolean, default: false },
    last: { type: Boolean, default: false },
});
</script>

<template>
    <div class="evidence-tag relative">
        <a
            :href="link.redirect_url"
            target="_blank"
            rel="noopener noreferrer nofollow ugc"
            class="group relative flex min-h-16 w-full items-center gap-3 rounded-sm py-3 pl-11 pr-4 text-left outline-none focus-visible:ring-3 focus-visible:ring-ring"
            :class="number % 2 ? 'rotate-[0.5deg]' : '-rotate-[0.5deg]'"
        >
            <span class="evidence-tag-paper" :class="{ 'is-highlight': highlight }" aria-hidden="true" />
            <span class="evidence-tag-hole" aria-hidden="true" />
            <span class="evidence-tag-ink relative w-9 shrink-0 border-r font-heading text-2xl font-bold leading-none tabular-nums" aria-hidden="true">
                {{ String(number).padStart(2, "0") }}
            </span>
            <span class="evidence-tag-ink relative shrink-0">
                <Coins v-if="!link.platform && link.link_type === 'donation'" class="size-5" aria-hidden="true" />
                <PlatformIcon v-else :platform="link.platform || 'custom'" class="size-5" />
            </span>
            <span class="evidence-tag-ink relative line-clamp-2 min-w-0 flex-1 text-sm font-semibold leading-snug">{{ link.title }}</span>
            <ArrowUpRight class="evidence-tag-ink relative size-4 shrink-0 transition-transform group-hover:-translate-y-0.5 group-hover:translate-x-0.5" />
        </a>
        <svg v-if="!last" class="evidence-tag-thread" viewBox="0 0 10 100" preserveAspectRatio="none" aria-hidden="true">
            <path d="M5 0Q-3 50 5 100" vector-effect="non-scaling-stroke" />
        </svg>
    </div>
</template>

<style scoped>
.evidence-tag a {
    transform-origin: 22px 50%;
}
.evidence-tag-ink {
    color: #2a2017;
    border-color: rgb(42 32 23 / 0.3);
}
/* Two gradients cut the left corners; drop-shadow follows the cut shape. */
.evidence-tag-paper {
    --paper: #dcc494;
    position: absolute;
    inset: 0;
    background:
        linear-gradient(135deg, transparent 14px, var(--paper) 14.5px) top / 100% 51% no-repeat,
        linear-gradient(45deg, transparent 14px, var(--paper) 14.5px) bottom / 100% 51% no-repeat;
    filter: drop-shadow(0 6px 6px rgb(0 0 0 / 0.45));
}
.evidence-tag-paper.is-highlight {
    --paper: var(--highlight);
}
.evidence-tag a:hover .evidence-tag-paper {
    --paper: #ead6ac;
}
.evidence-tag a:hover .evidence-tag-paper.is-highlight {
    --paper: color-mix(in oklab, var(--highlight) 80%, white);
}
.evidence-tag-hole {
    position: absolute;
    left: 13px;
    top: calc(50% - 9px);
    width: 18px;
    height: 18px;
    border: 4px solid #b98b47;
    border-radius: 9999px;
    background: #2b1b0e;
}
/* From this hole to the next one: a full tag plus the list gap. */
.evidence-tag-thread {
    position: absolute;
    left: 17px;
    top: 50%;
    z-index: 1;
    width: 10px;
    height: calc(100% + var(--evidence-gap, 1rem));
    overflow: visible;
    pointer-events: none;
    filter: drop-shadow(0 3px 2px rgb(0 0 0 / 0.5));
}
.evidence-tag-thread path {
    fill: none;
    stroke: #a63a32;
    stroke-width: 2;
}
</style>
