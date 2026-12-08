<script setup>
import { Head, Link, usePage } from "@inertiajs/vue3";
import axios from "axios";
import {
    Bookmark,
    ExternalLink,
    Film,
    LayoutList,
    Layers,
    Pencil,
    Play,
    Scissors,
    Search,
    Trash2,
    Users,
    Video,
} from "@lucide/vue";
import { computed, ref, watch } from "vue";
import { toast } from "vue-sonner";

import TacticalLayout from "@/Layouts/TacticalLayout.vue";
import { EmptyState, PageContainer, PageHeader, StatTile } from "@/Components/tactical";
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
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/Components/ui/dialog";
import { Input } from "@/Components/ui/input";
import { Label } from "@/Components/ui/label";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/Components/ui/select";
import { formatClipTime, parseClipTime } from "@/Utils/clipTime";

const props = defineProps({
    notes: { type: Array, default: () => [] },
    totalCount: { type: Number, default: 0 },
});

const page = usePage();
const authUser = computed(() => page.props.auth?.user || null);
const canUseNotes = computed(() => {
    const u = authUser.value;
    if (!u) return false;
    if (typeof u.can_use_timestamp_notes === "boolean") return u.can_use_timestamp_notes;
    const role = (u.role || "").toLowerCase();
    return role === "clips" || role === "clipper" || role === "admin" || !!u.is_admin;
});

const notesList = ref([...props.notes]);
watch(
    () => props.notes,
    (v) => {
        notesList.value = [...v];
    },
);

const totalNotes = ref(props.totalCount);
watch(
    () => props.totalCount,
    (v) => {
        totalNotes.value = v;
    },
);

const search = ref("");
const officerFilter = ref("__all__");
const viewMode = ref("list"); // "list" | "grouped"

const uniqueOfficers = computed(() => {
    const set = new Set();
    for (const n of notesList.value) {
        if (n.officer_name) set.add(n.officer_name);
    }
    return Array.from(set).sort((a, b) => a.localeCompare(b));
});

const uniqueVideosCount = computed(() => {
    return new Set(notesList.value.map((n) => n.video_id)).size;
});

const filteredNotes = computed(() => {
    const q = search.value.trim().toLowerCase();
    return notesList.value.filter((n) => {
        if (officerFilter.value !== "__all__" && n.officer_name !== officerFilter.value) {
            return false;
        }
        if (!q) return true;
        return (
            (n.note || "").toLowerCase().includes(q) ||
            (n.video_title || "").toLowerCase().includes(q) ||
            (n.officer_name || "").toLowerCase().includes(q) ||
            (n.video_id || "").toLowerCase().includes(q)
        );
    });
});

const groupedByVideo = computed(() => {
    const map = new Map();
    for (const n of filteredNotes.value) {
        if (!map.has(n.video_id)) {
            map.set(n.video_id, {
                video_id: n.video_id,
                video_title: n.video_title || n.video_id,
                officer_name: n.officer_name || null,
                items: [],
            });
        }
        map.get(n.video_id).items.push(n);
    }
    for (const group of map.values()) {
        group.items.sort((a, b) => a.timestamp_seconds - b.timestamp_seconds);
    }
    return Array.from(map.values());
});

const clipStudioHref = (note) => {
    const start = Math.max(0, note.timestamp_seconds - 15);
    const end = note.timestamp_seconds + 15;
    const params = new URLSearchParams({
        url: `https://www.youtube.com/watch?v=${note.video_id}`,
        start: String(start),
        end: String(end),
        title: note.note || note.video_title || "",
    });
    return `/clip-studio?${params.toString()}`;
};

// Edit Dialog
const editTarget = ref(null);
const editNoteText = ref("");
const editTimeText = ref("0:00");
const editing = ref(false);

const openEdit = (note) => {
    editTarget.value = note;
    editNoteText.value = note.note || "";
    editTimeText.value = formatClipTime(note.timestamp_seconds);
};

const editSeconds = computed(() => parseClipTime(editTimeText.value));
const canSaveEdit = computed(
    () =>
        editTarget.value &&
        editSeconds.value != null &&
        editSeconds.value >= 0 &&
        editSeconds.value <= 86400 &&
        editNoteText.value.trim().length > 0 &&
        !editing.value,
);

const saveEdit = async () => {
    if (!canSaveEdit.value) return;
    editing.value = true;
    try {
        const res = await axios.patch(`/api/v1/timestamp-notes/${editTarget.value.id}`, {
            note: editNoteText.value.trim(),
            timestamp_seconds: editSeconds.value,
        });
        const updated = res.data?.note;
        if (updated) {
            notesList.value = notesList.value.map((n) => (n.id === updated.id ? updated : n));
        }
        toast.success("Catatan timestamp diperbarui.");
        editTarget.value = null;
    } catch (err) {
        toast.error(err.response?.data?.message || "Gagal memperbarui catatan.");
    } finally {
        editing.value = false;
    }
};

// Delete confirmation
const deleteTarget = ref(null);
const deleting = ref(false);

const executeDelete = async () => {
    if (!deleteTarget.value || deleting.value) return;
    deleting.value = true;
    const target = deleteTarget.value;
    try {
        const res = await axios.delete(`/api/v1/timestamp-notes/${target.id}`);
        notesList.value = notesList.value.filter((n) => n.id !== target.id);
        if (typeof res.data?.total_count === "number") {
            totalNotes.value = res.data.total_count;
        } else {
            totalNotes.value = Math.max(0, totalNotes.value - 1);
        }
        toast.success("Catatan timestamp dihapus.");
        deleteTarget.value = null;
    } catch (err) {
        toast.error(err.response?.data?.message || "Gagal menghapus catatan.");
    } finally {
        deleting.value = false;
    }
};
</script>

<template>
    <Head title="Catatan Timestamp Saya" />

    <TacticalLayout>
        <PageContainer class="space-y-6 py-8">
            <PageHeader
                eyebrow="CLIPPER BOOKMARKS"
                title="Catatan Timestamp Saya"
                description="Semua catatan waktu YouTube personal Anda dari seluruh officer dan video dalam satu tempat."
            >
                <template #actions>
                    <Button as-child variant="secondary" size="sm">
                        <Link href="/multiview">
                            <Film class="size-4" /> Buka Multiview
                        </Link>
                    </Button>
                    <Button as-child size="sm">
                        <Link href="/clip-studio">
                            <Scissors class="size-4" /> Clip Studio
                        </Link>
                    </Button>
                </template>
            </PageHeader>

            <template v-if="!authUser">
                <Card>
                    <CardContent class="py-10">
                        <EmptyState
                            :icon="Bookmark"
                            title="Masuk untuk melihat catatan Anda"
                            description="Catatan timestamp bersifat personal per akun clipper & admin. Masuk terlebih dahulu untuk menyimpan dan mengelola semua catatan Anda."
                        >
                            <template #action>
                                <Button as-child>
                                    <Link href="/login">Masuk</Link>
                                </Button>
                            </template>
                        </EmptyState>
                    </CardContent>
                </Card>
            </template>

            <template v-else-if="!canUseNotes">
                <Card>
                    <CardContent class="py-10">
                        <EmptyState
                            :icon="Bookmark"
                            title="Khusus Akun Clipper & Admin"
                            description="Fitur catatan timestamp personal hanya tersedia untuk role Clipper (clips) dan Admin."
                        />
                    </CardContent>
                </Card>
            </template>

            <template v-else>
                <!-- Summary Stats -->
                <div class="grid gap-4 sm:grid-cols-3">
                    <StatTile label="Total Catatan" :value="totalNotes" :icon="Bookmark" />
                    <StatTile label="Video Ditandai" :value="uniqueVideosCount" :icon="Video" />
                    <StatTile label="Officer Ditandai" :value="uniqueOfficers.length" :icon="Users" />
                </div>

                <!-- Filters & View Switcher -->
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex flex-1 flex-col gap-2 sm:flex-row sm:items-center">
                        <div class="relative flex-1 sm:max-w-sm">
                            <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                v-model="search"
                                placeholder="Cari catatan, judul video, atau officer..."
                                class="pl-9"
                            />
                        </div>

                        <Select v-model="officerFilter">
                            <SelectTrigger class="w-full sm:w-52">
                                <SelectValue placeholder="Semua Officer" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="__all__">Semua Officer</SelectItem>
                                <SelectItem v-for="off in uniqueOfficers" :key="off" :value="off">
                                    {{ off }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>

                    <div class="flex items-center gap-1 rounded-lg border border-border bg-card p-1 self-start sm:self-auto">
                        <Button
                            size="sm"
                            :variant="viewMode === 'list' ? 'secondary' : 'ghost'"
                            class="h-7 px-2.5 text-xs"
                            @click="viewMode = 'list'"
                        >
                            <LayoutList class="size-3.5" /> Daftar
                        </Button>
                        <Button
                            size="sm"
                            :variant="viewMode === 'grouped' ? 'secondary' : 'ghost'"
                            class="h-7 px-2.5 text-xs"
                            @click="viewMode = 'grouped'"
                        >
                            <Layers class="size-3.5" /> Per Video
                        </Button>
                    </div>
                </div>

                <!-- Empty State -->
                <Card v-if="!filteredNotes.length">
                    <CardContent class="py-10">
                        <EmptyState
                            :icon="Bookmark"
                            :title="notesList.length ? 'Tidak ada catatan yang cocok' : 'Belum ada catatan timestamp'"
                            :description="notesList.length ? 'Coba ubah kata kunci pencarian atau filter officer.' : 'Buka halaman tonton (/watch) pada live stream atau replay mana saja, lalu klik Tandai Waktu untuk menyimpan catatan pertama Anda.'"
                        />
                    </CardContent>
                </Card>

                <!-- Flat List Mode -->
                <Card v-else-if="viewMode === 'list'">
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-3">
                        <CardTitle class="text-sm font-bold">
                            Daftar Catatan
                            <Badge variant="secondary" class="ml-2 font-mono">{{ filteredNotes.length }}</Badge>
                        </CardTitle>
                    </CardHeader>
                    <CardContent class="space-y-2">
                        <div
                            v-for="n in filteredNotes"
                            :key="n.id"
                            class="flex flex-col gap-2 rounded-lg border border-border/70 bg-muted/30 p-3 transition-colors hover:bg-accent/40 sm:flex-row sm:items-center sm:justify-between"
                        >
                            <div class="min-w-0 flex-1 space-y-1">
                                <div class="flex items-center gap-2">
                                    <Link
                                        :href="`/watch/${n.video_id}?t=${n.timestamp_seconds}`"
                                        class="inline-flex shrink-0 items-center gap-1 rounded-sm bg-primary/15 px-2 py-0.5 font-mono text-xs font-semibold text-primary hover:bg-primary hover:text-primary-foreground"
                                    >
                                        <Play class="size-3" />
                                        {{ formatClipTime(n.timestamp_seconds) }}
                                    </Link>
                                    <span class="truncate text-sm font-semibold text-foreground">{{ n.note }}</span>
                                </div>
                                <p class="truncate text-xs text-muted-foreground">
                                    <span v-if="n.officer_name" class="font-medium text-foreground/80">{{ n.officer_name }}</span>
                                    <span v-if="n.officer_name"> · </span>
                                    <Link :href="`/watch/${n.video_id}`" class="hover:underline">
                                        {{ n.video_title || n.video_id }}
                                    </Link>
                                </p>
                            </div>

                            <div class="flex shrink-0 items-center gap-1 self-end sm:self-auto">
                                <Button as-child size="icon" variant="ghost" class="size-8">
                                    <Link
                                        :href="`/watch/${n.video_id}?t=${n.timestamp_seconds}`"
                                        aria-label="Buka video di timestamp ini"
                                        title="Putar di detik ini"
                                    >
                                        <ExternalLink class="size-4" />
                                    </Link>
                                </Button>
                                <Button as-child size="icon" variant="ghost" class="size-8">
                                    <Link
                                        :href="clipStudioHref(n)"
                                        aria-label="Potong di Clip Studio"
                                        title="Potong di Clip Studio"
                                    >
                                        <Scissors class="size-4" />
                                    </Link>
                                </Button>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    class="size-8"
                                    aria-label="Edit catatan"
                                    @click="openEdit(n)"
                                >
                                    <Pencil class="size-4" />
                                </Button>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    class="size-8 text-muted-foreground hover:text-destructive"
                                    aria-label="Hapus catatan"
                                    @click="deleteTarget = n"
                                >
                                    <Trash2 class="size-4" />
                                </Button>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                <!-- Grouped by Video Mode -->
                <div v-else class="space-y-4">
                    <Card v-for="group in groupedByVideo" :key="group.video_id">
                        <CardHeader class="flex flex-row items-center justify-between gap-3 space-y-0 pb-3">
                            <div class="min-w-0">
                                <CardTitle class="flex items-center gap-2 text-sm font-bold">
                                    <Link :href="`/watch/${group.video_id}`" class="truncate hover:underline">
                                        {{ group.video_title }}
                                    </Link>
                                    <Badge variant="secondary" class="shrink-0 font-mono">
                                        {{ group.items.length }}
                                    </Badge>
                                </CardTitle>
                                <p v-if="group.officer_name" class="mt-0.5 text-xs text-muted-foreground">
                                    {{ group.officer_name }}
                                </p>
                            </div>
                            <Button as-child size="sm" variant="outline" class="shrink-0">
                                <Link :href="`/watch/${group.video_id}`">
                                    <ExternalLink class="size-3.5" /> Tonton
                                </Link>
                            </Button>
                        </CardHeader>
                        <CardContent class="space-y-1.5">
                            <div
                                v-for="n in group.items"
                                :key="n.id"
                                class="flex items-center gap-2 rounded-md border border-border/60 bg-muted/30 px-2.5 py-1.5"
                            >
                                <Link
                                    :href="`/watch/${n.video_id}?t=${n.timestamp_seconds}`"
                                    class="inline-flex shrink-0 items-center gap-1 rounded-sm bg-primary/15 px-1.5 py-0.5 font-mono text-xs font-semibold text-primary hover:bg-primary hover:text-primary-foreground"
                                >
                                    <Play class="size-3" />
                                    {{ formatClipTime(n.timestamp_seconds) }}
                                </Link>
                                <span class="min-w-0 flex-1 truncate text-sm text-foreground">{{ n.note }}</span>
                                <Button as-child size="icon" variant="ghost" class="size-7">
                                    <Link :href="clipStudioHref(n)" aria-label="Potong di Clip Studio">
                                        <Scissors class="size-3.5" />
                                    </Link>
                                </Button>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    class="size-7"
                                    aria-label="Edit catatan"
                                    @click="openEdit(n)"
                                >
                                    <Pencil class="size-3.5" />
                                </Button>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    class="size-7 text-muted-foreground hover:text-destructive"
                                    aria-label="Hapus catatan"
                                    @click="deleteTarget = n"
                                >
                                    <Trash2 class="size-3.5" />
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                </div>
            </template>
        </PageContainer>
    </TacticalLayout>

    <!-- Edit Dialog -->
    <Dialog :open="!!editTarget" @update:open="(v) => !v && (editTarget = null)">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Edit Catatan Timestamp</DialogTitle>
                <DialogDescription>Perbarui waktu atau keterangan catatan Anda.</DialogDescription>
            </DialogHeader>
            <form class="space-y-4" @submit.prevent="saveEdit">
                <div class="grid gap-2">
                    <Label for="edit-ts-time">Waktu Timestamp</Label>
                    <Input id="edit-ts-time" v-model="editTimeText" class="font-mono" placeholder="1:30" />
                </div>
                <div class="grid gap-2">
                    <Label for="edit-ts-note">Catatan</Label>
                    <Input id="edit-ts-note" v-model="editNoteText" maxlength="255" />
                </div>
                <DialogFooter>
                    <Button type="button" variant="outline" @click="editTarget = null">Batal</Button>
                    <Button type="submit" :disabled="!canSaveEdit">Simpan</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Delete Confirmation -->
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
