<script setup lang="ts">
import { Clock, Cpu, HardDrive, MemoryStick } from "lucide-vue-next";

// Live CPU / memory / disk for the home screen. Polls GET /server-status every 15 s
// while the tab is visible; a failed poll keeps the last figures and greys the dot.
type Status = {
  cpu?: { percent: number | null; cores: number | null; load: number[] | null } | null;
  memory?: { total: number; used: number; available: number; percent: number } | null;
  disk?: { path: string; total: number; used: number; free: number; percent: number } | null;
  uptime?: number | null;
  taken_at?: string;
};

const { api, apis } = usePanelAPI();
const status = ref<Status | null>(null);
const live = ref(false);
const loading = ref(true);

async function load() {
  try {
    status.value = await api(apis.serverStatus);
    live.value = true;
  } catch {
    live.value = false;
  } finally {
    loading.value = false;
  }
}

let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
  load();
  timer = setInterval(() => document.visibilityState === "visible" && load(), 15_000);
});
onBeforeUnmount(() => timer && clearInterval(timer));

const gb = (bytes?: number) => (bytes == null ? "—" : `${(bytes / 1024 ** 3).toFixed(bytes >= 100 * 1024 ** 3 ? 0 : 1)} GB`);
const tone = (p?: number | null) =>
  p == null ? "bg-gray-300 dark:bg-gray-700" : p >= 90 ? "bg-red-500" : p >= 70 ? "bg-amber-500" : "bg-emerald-500";
const uptime = computed(() => {
  const s = status.value?.uptime;
  if (s == null) return "—";
  const d = Math.floor(s / 86400), h = Math.floor((s % 86400) / 3600), m = Math.floor((s % 3600) / 60);
  return d ? `${d} d ${h} h` : h ? `${h} h ${m} min` : `${m} min`;
});

const meters = computed(() => {
  const s = status.value ?? {};
  return [
    {
      key: "cpu", label: "CPU", icon: Cpu, percent: s.cpu?.percent ?? null,
      detail: [s.cpu?.cores ? `${s.cpu.cores} cores` : null, s.cpu?.load ? `load ${s.cpu.load.map((v) => v.toFixed(2)).join(" · ")}` : null]
        .filter(Boolean).join(" — ") || "—",
    },
    {
      key: "memory", label: "Memory", icon: MemoryStick, percent: s.memory?.percent ?? null,
      detail: s.memory ? `${gb(s.memory.used)} of ${gb(s.memory.total)}` : "—",
    },
    {
      key: "disk", label: `Disk ${s.disk?.path ?? "/"}`, icon: HardDrive, percent: s.disk?.percent ?? null,
      detail: s.disk ? `${gb(s.disk.used)} of ${gb(s.disk.total)} · ${gb(s.disk.free)} free` : "—",
    },
  ];
});
</script>

<template>
  <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-white/10 dark:bg-gray-900">
    <div class="mb-4 flex items-center justify-between gap-3">
      <h2 class="font-semibold text-gray-900 dark:text-white">Server status</h2>
      <span class="inline-flex items-center gap-1.5 text-xs text-gray-500" :title="status?.taken_at ?? ''">
        <span class="relative flex h-2 w-2">
          <span v-if="live" class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-60" />
          <span class="relative inline-flex h-2 w-2 rounded-full" :class="live ? 'bg-emerald-500' : 'bg-gray-400'" />
        </span>
        {{ loading ? "Loading…" : live ? "Live" : "Offline" }}
      </span>
    </div>

    <ul class="space-y-4">
      <li v-for="m in meters" :key="m.key">
        <div class="mb-1.5 flex items-center justify-between gap-3 text-sm">
          <span class="inline-flex items-center gap-2 text-gray-700 dark:text-gray-300">
            <component :is="m.icon" class="h-4 w-4 text-gray-400" />
            {{ m.label }}
          </span>
          <span class="font-semibold tabular-nums text-gray-900 dark:text-white">
            {{ m.percent == null ? "—" : `${Math.round(m.percent)}%` }}
          </span>
        </div>
        <div class="h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
          <div class="h-full rounded-full transition-all duration-700" :class="tone(m.percent)"
            :style="{ width: `${Math.min(100, Math.max(m.percent ?? 0, m.percent ? 2 : 0))}%` }" />
        </div>
        <p class="mt-1 truncate text-xs text-gray-500" :title="m.detail">{{ m.detail }}</p>
      </li>
    </ul>

    <div class="mt-4 flex items-center justify-between border-t border-gray-100 pt-3 text-sm dark:border-white/10">
      <span class="inline-flex items-center gap-2 text-gray-500"><Clock class="h-4 w-4" /> Uptime</span>
      <span class="font-medium text-gray-900 dark:text-gray-100">{{ uptime }}</span>
    </div>
  </section>
</template>
