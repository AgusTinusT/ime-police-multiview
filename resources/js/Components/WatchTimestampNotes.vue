<script setup>
import { Link, usePage } from "@inertiajs/vue3";
import axios from "axios";
import {
    Bookmark,
    BookmarkPlus,
    Clock,
    ExternalLink,
    List,
    Loader2,
    Play,
    Scissors,
    Trash2,
} from "@lucide/vue";
import { computed, nextTick, ref, watch } from "vue";
import { toast } from "vue-sonner";

import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from "@/Components/ui/alert-dialog";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/Components/ui/card";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from "@/Components/ui/dialog";
import { Input } from "@/Components/ui/input";
import { formatClipTime, parseClipTime } from "@/Utils/clipTime";

const props = defineProps({
    stream: { type: Object, required: true },
    notes: { type: Array, default: () => [] },
    totalCount: { type: Number, default: 0 },
    getCurrentTime: { type: Function, required: true },
    seekTo: { type: Function, required: true },
});

const emit = defineEmits(["update:notes", "update:totalCount"]);

const page = usePage();
const authUser = computed(() => page.props.auth?.user || null);
const canUseNotes = computed(() => {
    const u = authUser.value;
    if (!u) return false;
    if (typeof u.can_use_timestamp_notes === "boolean") return u.can_use_timestamp_notes;
    const role = (u.role || "").toLowerCase();
    return role === "clips" || role === "clipper" || role === "admin" || !!u.is_admin;
});

const timeText = ref("0:00");
const noteText = ref("");
const saving = ref(false);
const noteInputWrap = ref(null);

const parsedSeconds = computed(() => parseClipTime(timeText.value));
const timeValid = computed(() => parsedSeconds.value != null && parsedSeconds.value >= 0 && parsedSeconds.value <= 86400);
const canSave = computed(() => canUseNotes.value && timeValid.value && noteText.value.trim().length > 0 && !saving.value);

const captureNow = () => {
    timeText.value = formatClipTime(props.getCurrentTime());
};

const captureAndFocus = async () => {
    captureNow();
    await nextTick();
    const el = noteInputWrap.value?.querySelector?.("input");
    el?.scrollIntoView?.({ block: "nearest", behavior: "smooth" });
    el?.focus?.();
};

defineExpose({ captureAndFocus });

watch(
    () => props.stream.video_id,
    () => {
        timeText.value = "0:00";
        noteText.value = "";
    },
);

const saveNote = async () => {
    if (!canSave.value) return;
    saving.value = true;
    try {
        const res = await axios.post("/api/v1/timestamp-notes", {
            video_id: props.stream.video_id,
            timestamp_seconds: parsedSeconds.value,
            note: noteText.value.trim(),
            video_title: props.stream.title || null,
            officer_name: props.stream.officer?.officer_name || props.stream.officer?.streamer_name || null,
        });
        const created = res.data?.note;
        if (created) {
            const next = [...props.notes, created].sort(
                (a, b) => a.timestamp_seconds - b.timestamp_seconds || a.id - b.id,
            );
            emit("update:notes", next);
        }
        if (typeof res.data?.total_count === "number") {
            emit("update:totalCount", res.data.total_count);
        }
        noteText.value = "";
        toast.success("Catatan timestamp tersimpan.");
    } catch (err) {
        const errors = err.response?.data?.errors;
        const first = errors ? Object.values(errors)[0]?.[0] : null;
        toast.error(first || err.response?.data?.message || "Gagal menyimpan catatan.");
    } finally {
        saving.value = false;
    }
};

const clipStudioHref = (note) => {
    const start = Math.max(0, note.timestamp_seconds - 15);
    const end = note.timestamp_seconds + 15;
    const params = new URLSearchParams({
        url: `https://www.youtube.com/watch?v=${note.video_id}`,
        start: String(start),
        end: String(end),
        title: note.note || props.stream.title || "",
    });
    return `/clip-studio?${params.toString()}`;
};

// Delete confirmation
const deleteTarget = ref(null);
const deleting = ref(false);

const confirmDelete = (note) => {
    deleteTarget.value = note;
};

const executeDelete = async () => {
    if (!deleteTarget.value || deleting.value) return;
    deleting.value = true;
    const target = deleteTarget.value;
    try {
        const res = await axios.delete(`/api/v1/timestamp-notes/${target.id}`);
        emit(
            "update:notes",
            props.notes.filter((n) => n.id !== target.id),
        );
        if (typeof res.data?.total_count === "number") {
            emit("update:totalCount", res.data.total_count);
        }
        if (allOpen.value) {
            allNotes.value = allNotes.value.filter((n) => n.id !== target.id);
        }
        toast.success("Catatan timestamp dihapus.");
        deleteTarget.value = null;
    } catch (err) {
        toast.error(err.response?.data?.message || "Gagal menghapus catatan.");
    } finally {
        deleting.value = false;
    }
};

// All notes modal (across all YouTube videos)
const allOpen = ref(false);
const allLoading = ref(false);
const allNotes = ref([]);

const openAllNotes = async () => {
    allOpen.value = true;
    if (!authUser.value) return;
    allLoading.value = true;
    try {
        const res = await axios.get("/api/v1/timestamp-notes");
        allNotes.value = res.data?.notes || [];
        if (typeof res.data?.total_count === "number") {
            emit("update:totalCount", res.data.total_count);
        }
    } catch {
        toast.error("Gagal memuat semua catatan.");
    } finally {
        allLoading.value = false;
    }
};
</script>

<template>
    <Card>
        <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-3">
            <CardTitle class="flex items-center gap-2 text-sm font-bold">
                <Bookmark class="size-4 text-primary" />
                <span>Catatan Timestamp Saya</span>
                <Badge variant="secondary" class="font-mono">{{ notes.length }}</Badge>
            </CardTitle>

            <Button
                v-if="canUseNotes"
                size="sm"
                variant="ghost"
                class="h-7 gap-1.5 px-2 text-xs text-muted-foreground"
                @click="openAllNotes"
            >
                <List class="size-3.5" />
                <span>Total: {{ totalCount }}</span>
            </Button>
        </CardHeader>

        <CardContent class="space-y-3">
            <template v-if="canUseNotes">
                <form class="flex flex-col gap-2 sm:flex-row" @submit.prevent="saveNote">
                    <div class="flex items-center gap-1.5">
                        <Input
                            v-model="timeText"
                            aria-label="Waktu timestamp"
                            placeholder="0:00"
                            class="w-24 font-mono text-xs"
                        />
                        <Button
                            type="button"
                            size="icon"
                            variant="outline"
                            aria-label="Ambil waktu video saat ini"
                            title="Ambil waktu video saat ini"
                            @click="captureNow"
                        >
                            <Clock class="size-4" />
                        </Button>
                    </div>
                    <div ref="noteInputWrap" class="flex flex-1 items-center gap-1.5">
                        <Input
                            v-model="noteText"
                            maxlength="255"
                            aria-label="Isi catatan timestamp"
                            placeholder="Tulis catatan momen (misal: pengejaran Vinewood)..."
                            class="text-sm"
                        />
                        <Button type="submit" size="sm" :disabled="!canSave">
                            <Loader2 v-if="saving" class="size-4 motion-safe:animate-spin" />
                            <BookmarkPlus v-else class="size-4" />
                            <span class="hidden sm:inline">Simpan</span>
                        </Button>
                    </div>
                </form>

                <p v-if="!timeValid" class="text-xs text-destructive">
                    Format waktu tidak valid. Gunakan detik (90) atau mm:ss (1:30).
                </p>

                <ul v-if="notes.length" class="space-y-1.5">
                    <li
                        v-for="n in notes"
                        :key="n.id"
                        class="group flex items-center gap-2 rounded-md border border-border/60 bg-muted/40 px-2.5 py-1.5 transition-colors hover:bg-accent/50"
                    >
                        <button
                            type="button"
                            class="inline-flex shrink-0 items-center gap-1 rounded-sm bg-primary/15 px-1.5 py-0.5 font-mono text-xs font-semibold text-primary hover:bg-primary hover:text-primary-foreground"
                            @click="seekTo(n.timestamp_seconds)"
                        >
                            <Play class="size-3" />
                            {{ formatClipTime(n.timestamp_seconds) }}
                        </button>

                        <span class="min-w-0 flex-1 truncate text-sm text-foreground" :title="n.note">
                            {{ n.note }}
                        </span>

                        <div class="flex shrink-0 items-center gap-1">
                            <Button
                                as-child
                                size="icon"
                                variant="ghost"
                                class="size-7 text-muted-foreground hover:text-foreground"
                            >
                                <Link
                                    :href="clipStudioHref(n)"
                                    aria-label="Kirim ke Clip Studio"
                                    title="Potong di Clip Studio"
                                >
                                    <Scissors class="size-3.5" />
                                </Link>
                            </Button>
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                class="size-7 text-muted-foreground hover:text-destructive"
                                aria-label="Hapus catatan timestamp"
                                @click="confirmDelete(n)"
                            >
                                <Trash2 class="size-3.5" />
                            </Button>
                        </div>
                    </li>
                </ul>

                <p v-else class="text-xs text-muted-foreground">
                    Belum ada catatan timestamp di video ini. Klik tombol jam untuk mengambil waktu video saat ini.
                </p>
            </template>

            <div
                v-else-if="authUser"
                class="rounded-lg border border-dashed border-border p-3 text-xs text-muted-foreground"
            >
                Fitur catatan timestamp personal hanya tersedia untuk akun Clipper dan Admin.
            </div>

            <div
                v-else
                class="flex flex-col items-start justify-between gap-2 rounded-lg border border-dashed border-border p-3 sm:flex-row sm:items-center"
            >
                <p class="text-xs text-muted-foreground">
                    Masuk sebagai clipper untuk menandai timestamp secara personal dan melacak jumlah catatan Anda.
                </p>
                <Button as-child size="sm" variant="secondary">
                    <Link href="/login">Masuk</Link>
                </Button>
            </div>
        </CardContent>
    </Card>

    <Dialog v-model:open="allOpen">
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    <Bookmark class="size-4 text-primary" />
                    <span>Semua Catatan Timestamp</span>
                    <Badge variant="secondary" class="font-mono">{{ totalCount }}</Badge>
                </DialogTitle>
                <DialogDescription>
                    Daftar catatan waktu YouTube personal Anda di semua siaran dan replay.
                </DialogDescription>
            </DialogHeader>

            <div v-if="allLoading" class="flex items-center justify-center py-8 text-sm text-muted-foreground">
                <Loader2 class="mr-2 size-4 motion-safe:animate-spin" /> Memuat catatan...
            </div>

            <ul v-else-if="allNotes.length" class="max-h-96 space-y-2 overflow-y-auto pr-1">
                <li
                    v-for="n in allNotes"
                    :key="`all-${n.id}`"
                    class="flex items-start justify-between gap-2 rounded-md border border-border bg-muted/30 p-2.5"
                >
                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex items-center gap-2">
                            <Link
                                :href="`/watch/${n.video_id}?t=${n.timestamp_seconds}`"
                                class="inline-flex shrink-0 items-center gap-1 rounded-sm bg-primary/15 px-1.5 py-0.5 font-mono text-xs font-semibold text-primary hover:bg-primary hover:text-primary-foreground"
                                @click="allOpen = false"
                            >
                                <Play class="size-3" />
                                {{ formatClipTime(n.timestamp_seconds) }}
                            </Link>
                            <span class="truncate text-sm font-medium text-foreground">{{ n.note }}</span>
                        </div>
                        <p class="truncate text-xs text-muted-foreground">
                            {{ n.officer_name ? `${n.officer_name} · ` : "" }}{{ n.video_title || n.video_id }}
                        </p>
                    </div>

                    <div class="flex shrink-0 items-center gap-1">
                        <Button as-child size="icon" variant="ghost" class="size-7">
                            <Link
                                :href="`/watch/${n.video_id}?t=${n.timestamp_seconds}`"
                                aria-label="Buka video di timestamp ini"
                                @click="allOpen = false"
                            >
                                <ExternalLink class="size-3.5" />
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            class="size-7 text-muted-foreground hover:text-destructive"
                            aria-label="Hapus catatan"
                            @click="confirmDelete(n)"
                        >
                            <Trash2 class="size-3.5" />
                        </Button>
                    </div>
                </li>
            </ul>

            <p v-else class="py-6 text-center text-sm text-muted-foreground">
                Belum ada catatan timestamp tersimpan.
            </p>
        </DialogContent>
    </Dialog>

    <AlertDialog :open="!!deleteTarget" @update:open="(v) => !v && (deleteTarget = null)">
        <AlertDialogContent>
            <AlertDialogHeader>
                <AlertDialogTitle>Hapus catatan timestamp?</AlertDialogTitle>
                <AlertDialogDescription>
                    Catatan "{{ deleteTarget?.note }}" pada {{ formatClipTime(deleteTarget?.timestamp_seconds || 0) }} akan dihapus permanen.
                </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
                <AlertDialogCancel :disabled="deleting">Batal</AlertDialogCancel>
                <AlertDialogAction :disabled="deleting" @click="executeDelete">Hapus</AlertDialogAction>
            </AlertDialogFooter>
        </AlertDialogContent>
    </AlertDialog>
</template>
