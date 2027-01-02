<script setup>
// Identity block of the "Evidence Board" bio-link theme: the officer's photo as
// a polaroid pinned to the board, callsign and department as label tape.
import { computed, ref, watch } from "vue";
import { DeptBadge, LiveBadge } from "@/Components/tactical";
import VerifiedBadge from "@/Components/BioLink/VerifiedBadge.vue";

const props = defineProps({
    officer: { type: Object, required: true },
    verified: { type: Boolean, default: false },
    streamerName: { type: String, default: "" },
    // Only when no live card follows, so LIVE is never shown twice.
    showLive: { type: Boolean, default: false },
});

const failed = ref(false);
watch(
    () => props.officer.avatar_url,
    () => {
        failed.value = false;
    },
);
const initials = computed(() =>
    (props.officer.officer_name || "OP")
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0])
        .join("")
        .toUpperCase(),
);
</script>

<template>
    <div class="flex flex-col items-center">
        <div class="evidence-paper relative w-56 max-w-full -rotate-2 p-3 pb-4">
            <span class="evidence-pin absolute -top-2 left-1/2 size-4 -translate-x-1/2" aria-hidden="true" />
            <div class="relative flex aspect-square items-center justify-center overflow-hidden bg-muted">
                <img
                    v-if="officer.avatar_url && !failed"
                    :src="officer.avatar_url"
                    :alt="`Foto ${officer.officer_name}`"
                    class="size-full object-cover"
                    @error="failed = true"
                />
                <span v-else class="font-heading text-5xl font-bold text-muted-foreground" aria-hidden="true">{{ initials }}</span>
                <LiveBadge v-if="showLive" class="absolute right-2 top-2" />
            </div>
            <h1 class="mt-3 font-heading text-2xl font-bold leading-tight text-foreground wrap-break-word">
                {{ officer.officer_name }}
                <VerifiedBadge v-if="verified" class="inline size-5 align-text-bottom text-dept-lspd" />
            </h1>
            <p v-if="streamerName" class="mt-0.5 text-sm text-foreground">{{ streamerName }}</p>
            <p class="mt-0.5 text-sm text-muted-foreground">{{ officer.rank || "Officer" }}</p>
        </div>
        <div class="mt-5 flex flex-wrap items-center justify-center gap-2">
            <DeptBadge :department="officer.department || 'POLICE'" class="rounded-sm bg-background px-2.5 py-1 shadow-md" />
            <span v-if="officer.callsign" class="rounded-sm bg-background px-2.5 py-1 font-mono text-xs font-semibold text-foreground shadow-md">
                {{ officer.callsign }}
            </span>
        </div>
    </div>
</template>
