<script setup lang="ts">
import { CheckCircle2, Download, Loader2, RefreshCw, TriangleAlert, X } from "lucide-vue-next";

// Shown on every page: a new version is available (Update now), an update is running
// (live last lines of its log), or the last one just finished. The API caches the
// git check for an hour, so this costs one cheap request per page load.
type Status = {
  installed: { version: string };
  check: { available: boolean; version: string | null; behind: number; helper_changed: boolean; error: string | null };
  state: { status: "idle" | "running" | "succeeded" | "failed"; finished_at?: string; to?: string; message?: string };
  auto_update: boolean;
  log: string[];
};

const { api, apis } = usePanelAPI();
const status = ref<Status | null>(null);
const busy = ref(false);
const dismissed = useCookie<string | null>("panel_update_dismissed", { maxAge: 60 * 60 * 24 });
let timer: ReturnType<typeof setTimeout> | undefined;

async function load() {
  try {
    status.value = await api(apis.update);
  } catch {
    // The API restarts at the end of an update: keep polling until it answers again.
  }
  clearTimeout(timer);
  if (status.value?.state.status === "running") timer = setTimeout(load, 4000);
}

async function update() {
  busy.value = true;
  try {
    await api(apis.update, { method: "POST" });
    await load();
  } finally {
    busy.value = false;
  }
}

onMounted(load);
onBeforeUnmount(() => clearTimeout(timer));

const justFinished = computed(() => {
  const s = status.value?.state;
  return s && (s.status === "succeeded" || s.status === "failed") && s.finished_at
    && Date.now() - new Date(s.finished_at).getTime() < 15 * 60 * 1000;
});
const route = useRoute();
const mode = computed(() => {
  const s = status.value;
  if (!s) return null;
  if (route.path === "/updates" && s.state.status !== "running") return null; // the page says it all
  if (s.state.status === "running") return "running";
  if (justFinished.value) return s.state.status;
  if (s.check.available && dismissed.value !== s.check.version) return "available";
  return null;
});
</script>

<template>
  <div v-if="mode" class="mx-4 mt-4 mb-6 sm:mx-6 lg:mx-8">
    <!-- A new version -->
    <div v-if="mode === 'available'" class="flex flex-wrap items-center gap-3 rounded-2xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-100">
      <RefreshCw class="h-5 w-5 shrink-0 text-blue-600 dark:text-blue-300" />
      <p class="min-w-0 flex-1">
        <b>Ariya cPanel {{ status!.check.version }}</b> is available — you have {{ status!.installed.version }}
        ({{ status!.check.behind }} change{{ status!.check.behind === 1 ? "" : "s" }}).
        <span v-if="status!.auto_update" class="text-blue-700/80 dark:text-blue-200/70">It installs automatically tonight.</span>
        <span v-if="status!.check.helper_changed" class="block text-amber-700 dark:text-amber-300">This version also changes the root helper: after updating, run setup-root.sh with sudo (see Updates).</span>
      </p>
      <NuxtLink to="/updates" class="rounded-xl px-3 py-1.5 font-medium text-blue-700 hover:bg-blue-100 dark:text-blue-200 dark:hover:bg-blue-500/20">What's new</NuxtLink>
      <button :disabled="busy" class="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-1.5 font-semibold text-white shadow-sm hover:bg-blue-700 disabled:opacity-60" @click="update">
        <Loader2 v-if="busy" class="h-4 w-4 animate-spin" /><Download v-else class="h-4 w-4" /> Update now
      </button>
      <button class="rounded-lg p-1 text-blue-700/60 hover:bg-blue-100 dark:text-blue-200/60 dark:hover:bg-blue-500/20" title="Hide for a day" @click="dismissed = status!.check.version">
        <X class="h-4 w-4" />
      </button>
    </div>

    <!-- Running -->
    <div v-else-if="mode === 'running'" class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100">
      <div class="flex items-center gap-3">
        <Loader2 class="h-5 w-5 shrink-0 animate-spin text-amber-600" />
        <p class="flex-1"><b>Updating Ariya cPanel…</b> This takes a few minutes; the panel reloads itself for a moment at the end.</p>
        <NuxtLink to="/updates" class="rounded-xl px-3 py-1.5 font-medium hover:bg-amber-100 dark:hover:bg-amber-500/20">Full log</NuxtLink>
      </div>
      <pre v-if="status!.log.length" class="mt-2 max-h-32 overflow-auto rounded-lg bg-white/70 p-2 text-xs leading-5 text-gray-700 dark:bg-black/30 dark:text-gray-300">{{ status!.log.slice(-5).join("\n") }}</pre>
    </div>

    <!-- Finished -->
    <div v-else class="flex items-center gap-3 rounded-2xl border px-4 py-3 text-sm"
      :class="mode === 'succeeded' ? 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-100' : 'border-red-200 bg-red-50 text-red-900 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-100'">
      <CheckCircle2 v-if="mode === 'succeeded'" class="h-5 w-5 shrink-0 text-emerald-600" />
      <TriangleAlert v-else class="h-5 w-5 shrink-0 text-red-600" />
      <p class="flex-1">
        <template v-if="mode === 'succeeded'"><b>Updated to {{ status!.state.to }}.</b> Reload the page to use the new version.</template>
        <template v-else><b>The update failed.</b> {{ status!.state.message ?? "The panel kept running the previous version where it could." }}</template>
      </p>
      <NuxtLink to="/updates" class="rounded-xl px-3 py-1.5 font-medium hover:bg-black/5 dark:hover:bg-white/10">Log</NuxtLink>
      <button v-if="mode === 'succeeded'" class="rounded-xl bg-emerald-600 px-4 py-1.5 font-semibold text-white hover:bg-emerald-700" @click="() => reloadNuxtApp({ force: true })">Reload</button>
    </div>
  </div>
</template>
