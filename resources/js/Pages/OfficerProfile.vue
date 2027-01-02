<script setup>
import { Head, Link, router, usePage } from "@inertiajs/vue3";
import { computed, ref, watch } from "vue";
import { toast } from "vue-sonner";
import { ArrowLeft, Clock3, ExternalLink, Link2, Pencil, Play, Share2, ShieldCheck } from "@lucide/vue";

import TacticalLayout from "@/Layouts/TacticalLayout.vue";
import OfficerClaimModal from "@/Components/OfficerClaimModal.vue";
import OfficerSubscribeButton from "@/Components/OfficerSubscribeButton.vue";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import { Card } from "@/Components/ui/card";
import { DeptBadge, HiatusBadge, LiveBadge, OfficerAvatar, PageContainer } from "@/Components/tactical";
import { useDirectoryReturn } from "@/Composables/useDirectoryReturn";
import { formatClipTime } from "@/Utils/clipTime";

const props = defineProps({
    officer: { type: Object, required: true },
    liveStream: { type: Object, default: null },
    moments: { type: Array, default: () => [] },
    colleagues: { type: Array, default: () => [] },
    claimState: { type: String, default: "none" },
    openClaim: { type: Boolean, default: false },
    meta: { type: Object, default: () => ({}) },
});

const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);
const isOwner = computed(() => props.claimState === "owner");
const isClaimed = computed(() => ["owner", "claimed"].includes(props.claimState));

const { backToDirectory, forgetDirectory } = useDirectoryReturn();
const directoryUrl = computed(() => `/officers?dept=${encodeURIComponent(props.officer.department || "")}`);

const CLAIM_CARDS = {
    available: {
        title: "Ini profilmu?",
        text: "Klaim untuk mengatur foto, data, dan bio-link sendiri.",
        action: "Klaim profil ini",
    },
    pending_mine: {
        title: "Klaimmu belum selesai",
        text: "Buka untuk melihat langkah berikutnya atau membatalkan pengajuan.",
        action: "Lihat klaim saya",
    },
    pending_other: {
        title: "Klaim sedang diproses",
        text: "Profil ini sedang diajukan oleh akun lain. Hubungi admin bila ini profilmu.",
    },
    pending_elsewhere: {
        title: "Ini profilmu?",
        text: "Kamu masih punya klaim untuk profil lain. Selesaikan atau batalkan dulu klaim itu.",
        action: "Lihat klaim saya",
    },
};
const claimCard = computed(() => {
    if (props.claimState === "sign_in") {
        return {
            ...CLAIM_CARDS.available,
            action: signedIn.value ? "Verifikasi email untuk klaim" : "Masuk untuk klaim",
            href: `/officers/${props.officer.id}/klaim`,
        };
    }
    return CLAIM_CARDS[props.claimState] || null;
});
const canOpenClaim = computed(() => !!claimCard.value?.action && !claimCard.value.href);

const showClaim = ref(props.openClaim && canOpenClaim.value);
// Inertia reuses this page when moving between profiles.
watch(
    () => props.officer.id,
    () => {
        showClaim.value = props.openClaim && canOpenClaim.value;
    },
);

// A token, a submission or an approval may have happened inside the dialog.
const closeClaim = () => {
    showClaim.value = false;
    router.visit(props.officer.profile_url, { replace: true, preserveScroll: true, preserveState: true });
};

const dutyTime = computed(() => {
    const minutes = props.officer.monthly_duty_minutes;
    return minutes >= 60 ? `${Math.floor(minutes / 60).toLocaleString("id-ID")} jam` : `${minutes} menit`;
});

const lastLive = computed(() => {
    if (props.liveStream) return "Sekarang";
    if (!props.officer.last_duty_at) return "Belum ada";
    const date = new Date(props.officer.last_duty_at);
    const startOfDay = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
    const days = Math.round((startOfDay(new Date()) - startOfDay(date)) / 86400000);
    if (days <= 0) return "Hari ini";
    if (days === 1) return "Kemarin";
    if (days < 30) return `${days} hari lalu`;
    return date.toLocaleDateString("id-ID", { day: "numeric", month: "short", year: "numeric" });
});

const stats = computed(() => [
    { label: "Patroli bulan ini", value: dutyTime.value },
    { label: "Terakhir live", value: lastLive.value },
    { label: "Subscriber", value: props.officer.subscriber_count.toLocaleString("id-ID") },
]);

const facts = computed(() =>
    [
        ["Kesatuan", props.officer.agency_name],
        ["Divisi", props.officer.division],
        ["Station", props.officer.station],
        ["Nomor badge", props.officer.badge_number],
        ["Nama streamer", props.officer.streamer_name],
    ].filter(([, value]) => value),
);

const share = async () => {
    const url = window.location.origin + props.officer.profile_url;
    if (navigator.share) {
        try {
            await navigator.share({ title: props.officer.officer_name, url });
        } catch {
            // Closing the share sheet is not an error.
        }
        return;
    }
    try {
        await navigator.clipboard.writeText(url);
        toast.success("Tautan profil disalin.");
    } catch {
        toast.error("Tautan gagal disalin. Salin dari bilah alamat browser.");
    }
};
</script>

<template>
    <TacticalLayout>
        <Head>
            <title>{{ meta.title || officer.officer_name }}</title>
            <meta name="description" :content="meta.description || ''" />
        </Head>

        <PageContainer size="xl" class="pb-16 pt-6 sm:pt-8">
            <Link
                :href="directoryUrl"
                class="mb-5 inline-flex min-h-10 items-center gap-2 rounded-md text-sm font-medium text-muted-foreground outline-none transition-colors hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50"
                @click="backToDirectory"
            >
                <ArrowLeft class="size-4" /> Direktori Perwira
            </Link>

            <!-- On phones both columns dissolve so the cards can follow one reading order. -->
            <div class="grid gap-5 lg:grid-cols-[20rem_minmax(0,1fr)] lg:items-start">
                <div class="contents lg:block lg:space-y-5">
                    <Card class="order-1 gap-0 p-5">
                        <OfficerAvatar
                            :src="officer.avatar_url"
                            :name="officer.officer_name"
                            :live="!!liveStream"
                            size="xl"
                            :class="officer.is_hiatus && 'opacity-60'"
                        />
                        <div class="mt-4 flex flex-wrap items-center gap-2">
                            <DeptBadge :dept="officer.department" />
                            <LiveBadge v-if="liveStream" />
                            <HiatusBadge v-else-if="officer.is_hiatus" />
                            <Badge v-if="isClaimed" variant="success" class="gap-1">
                                <ShieldCheck class="size-3" /> Terverifikasi
                            </Badge>
                            <Badge v-else variant="warning">Belum diklaim</Badge>
                        </div>
                        <h1 class="mt-3 font-heading text-3xl font-bold leading-tight text-foreground wrap-break-word">
                            {{ officer.officer_name }}
                        </h1>
                        <p class="mt-1 text-sm text-muted-foreground">
                            {{ officer.rank }} · <span class="font-mono">{{ officer.callsign }}</span>
                        </p>

                        <div class="mt-5 flex flex-wrap gap-2">
                            <template v-if="isOwner">
                                <Button as-child class="min-h-10 flex-1 px-3">
                                    <Link href="/settings?tab=officer"><Pencil class="size-4" /> Edit profil</Link>
                                </Button>
                                <Button as-child variant="outline" class="min-h-10 flex-1 px-3">
                                    <Link href="/settings?tab=biolink"><Link2 class="size-4" /> Bio-link</Link>
                                </Button>
                            </template>
                            <OfficerSubscribeButton
                                v-else
                                :key="officer.id"
                                :officer-id="officer.id"
                                :officer-name="officer.officer_name"
                                class="h-10 flex-1"
                            />
                            <Button v-if="officer.bio_slug && !isOwner" as-child variant="outline" class="min-h-10 flex-1">
                                <Link :href="`/@${officer.bio_slug}`"><Link2 class="size-4" /> Bio-link</Link>
                            </Button>
                            <Button type="button" variant="outline" size="icon" class="size-10" aria-label="Bagikan profil" title="Bagikan profil" @click="share">
                                <Share2 class="size-4" />
                            </Button>
                        </div>
                    </Card>

                    <Card v-if="claimCard" class="order-3 gap-0 border-primary/50 bg-primary/10 p-5">
                        <h2 class="text-base font-semibold text-foreground">{{ claimCard.title }}</h2>
                        <p class="mt-1 text-sm leading-relaxed text-foreground/80">{{ claimCard.text }}</p>
                        <Button v-if="claimCard.href" as-child class="mt-4 min-h-10 w-full">
                            <Link :href="claimCard.href">{{ claimCard.action }}</Link>
                        </Button>
                        <Button v-else-if="claimCard.action" type="button" class="mt-4 min-h-10 w-full" @click="showClaim = true">
                            {{ claimCard.action }}
                        </Button>
                    </Card>

                    <Card class="order-6 gap-0 p-5">
                        <h2 class="text-base font-semibold text-foreground">Data dinas</h2>
                        <dl class="mt-3 space-y-2.5 text-sm">
                            <div v-for="[label, value] in facts" :key="label" class="flex justify-between gap-4">
                                <dt class="shrink-0 text-muted-foreground">{{ label }}</dt>
                                <dd class="min-w-0 text-right font-medium text-foreground wrap-break-word">{{ value }}</dd>
                            </div>
                        </dl>
                        <Button v-if="officer.youtube_url" as-child variant="outline" class="mt-4 min-h-10 w-full">
                            <a :href="officer.youtube_url" target="_blank" rel="noopener">
                                <ExternalLink class="size-4" /> Buka channel YouTube
                            </a>
                        </Button>
                    </Card>
                </div>

                <div class="contents lg:block lg:space-y-5">
                    <Card v-if="liveStream" class="order-2 gap-0 border-live/50 p-5">
                        <div class="grid gap-5 sm:grid-cols-[15rem_minmax(0,1fr)] sm:items-center">
                            <img :src="liveStream.thumbnail" alt="" class="aspect-video w-full rounded-md bg-muted object-cover" />
                            <div class="min-w-0">
                                <LiveBadge :viewers="liveStream.viewers_count" />
                                <h2 class="mt-2 line-clamp-2 text-lg font-semibold leading-snug text-foreground">{{ liveStream.title }}</h2>
                                <Button as-child class="mt-4 min-h-10">
                                    <Link :href="`/watch/${liveStream.video_id}`"><Play class="size-4" /> Tonton sekarang</Link>
                                </Button>
                            </div>
                        </div>
                    </Card>

                    <Card class="order-4 p-5">
                        <dl class="grid grid-cols-3 divide-x divide-border">
                            <div v-for="stat in stats" :key="stat.label" class="flex min-w-0 flex-col justify-between gap-1 px-3 first:pl-0 last:pr-0 sm:px-5">
                                <dt class="text-xs text-muted-foreground sm:text-sm">{{ stat.label }}</dt>
                                <dd class="font-heading text-lg font-bold leading-tight text-foreground sm:text-3xl">{{ stat.value }}</dd>
                            </div>
                        </dl>
                    </Card>

                    <Card v-if="moments.length" class="order-5 gap-0 p-5">
                        <div class="flex items-baseline justify-between gap-3">
                            <h2 class="text-base font-semibold text-foreground">Momen aksi</h2>
                            <Link href="/momen" class="text-sm font-medium text-primary hover:underline">Semua momen</Link>
                        </div>
                        <ul class="mt-4 grid grid-cols-2 gap-4 md:grid-cols-3">
                            <li v-for="moment in moments" :key="moment.id">
                                <Link
                                    :href="`/watch/${moment.video_id}?t=${moment.start_seconds}&clip=${moment.id}`"
                                    class="group block rounded-md outline-none focus-visible:ring-3 focus-visible:ring-ring/50"
                                >
                                    <span class="relative block">
                                        <img
                                            :src="`https://i.ytimg.com/vi/${moment.video_id}/mqdefault.jpg`"
                                            alt=""
                                            loading="lazy"
                                            class="aspect-video w-full rounded-md bg-muted object-cover"
                                        />
                                        <span class="absolute bottom-1.5 left-1.5 inline-flex items-center gap-1 rounded-sm bg-background/90 px-1.5 py-0.5 font-mono text-xs text-foreground">
                                            <Clock3 class="size-3" /> {{ formatClipTime(moment.start_seconds) }}
                                        </span>
                                    </span>
                                    <span class="mt-2 line-clamp-2 text-sm font-medium leading-snug text-foreground group-hover:text-primary">{{ moment.title }}</span>
                                </Link>
                            </li>
                        </ul>
                    </Card>

                    <Card v-if="colleagues.length" class="order-7 gap-0 p-5">
                        <h2 class="text-base font-semibold text-foreground">Rekan satu kesatuan</h2>
                        <ul class="mt-3 grid gap-x-6 gap-y-1 sm:grid-cols-2">
                            <li v-for="mate in colleagues" :key="mate.id">
                                <Link
                                    :href="mate.profile_url"
                                    class="flex items-center gap-3 rounded-md p-2 outline-none transition-colors hover:bg-accent/50 focus-visible:ring-3 focus-visible:ring-ring/50"
                                    @click="forgetDirectory"
                                >
                                    <OfficerAvatar :src="mate.avatar_url" :name="mate.officer_name" :live="mate.is_live" />
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-semibold text-foreground">{{ mate.officer_name }}</span>
                                        <span class="block truncate text-xs text-muted-foreground">{{ mate.rank }} · {{ mate.callsign }}</span>
                                    </span>
                                    <LiveBadge v-if="mate.is_live" />
                                </Link>
                            </li>
                        </ul>
                    </Card>
                </div>
            </div>
        </PageContainer>

        <OfficerClaimModal :show="showClaim" :officer="officer" @close="closeClaim" />
    </TacticalLayout>
</template>
