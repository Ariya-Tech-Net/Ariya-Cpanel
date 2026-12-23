<script setup lang="ts">
import {
  Activity, AtSign, BookOpen, Cloud, Cpu, Download, FileLock2, Forward, Globe, History, Inbox, KeyRound, Lock,
  Mail, Mails, MailPlus, Network, Palette, Plus, Search, Server, ServerCog, Settings, ShieldCheck, Users,
} from "lucide-vue-next";

useHead({ title: "Home" });

type Tool = { label: string; to: string; icon: any; hint: string };
type Group = { title: string; icon: any; tone: string; tools: Tool[] };

// The cPanel home: every function as a tile, grouped, with a filter box on top.
const allGroups: Group[] = [
  {
    title: "Domains", icon: Globe, tone: "from-blue-500 to-blue-600",
    tools: [
      { label: "Sites", to: "/sites", icon: Globe, hint: "domains websites nginx vhost" },
      { label: "Add site", to: "/sites/create", icon: Plus, hint: "new domain website create" },
      { label: "All nginx sites", to: "/server-sites", icon: Server, hint: "existing projects vhosts" },
      { label: "Import server sites", to: "/server-sites", icon: Download, hint: "import existing nginx vhosts adopt move projects" },
      { label: "DNS zones", to: "/dns", icon: Network, hint: "cloudflare records a cname mx txt zone editor" },
    ],
  },
  {
    title: "Security", icon: ShieldCheck, tone: "from-emerald-500 to-emerald-600",
    tools: [
      { label: "SSL certificates", to: "/certificates", icon: Lock, hint: "https tls letsencrypt" },
      { label: "Issue certificate", to: "/certificates/create", icon: FileLock2, hint: "new ssl https letsencrypt" },
      { label: "Activity log", to: "/activity", icon: History, hint: "audit history who changed" },
    ],
  },
  {
    title: "Email", icon: Mail, tone: "from-amber-500 to-orange-500",
    tools: [
      { label: "Email domains", to: "/mail/domains", icon: AtSign, hint: "mail domain mx spf dkim dmarc deliverability" },
      { label: "Email accounts", to: "/mail/accounts", icon: Inbox, hint: "mailbox user password imap" },
      { label: "Create account", to: "/mail/accounts/create", icon: MailPlus, hint: "new mailbox email" },
      { label: "Forwarders", to: "/mail/forwarders", icon: Forward, hint: "alias redirect catch-all" },
      { label: "Mail queue", to: "/mail/queue", icon: Mails, hint: "postfix deferred outgoing" },
    ],
  },
  {
    title: "Server", icon: ServerCog, tone: "from-violet-500 to-purple-600",
    tools: [
      { label: "Services", to: "/services", icon: Activity, hint: "restart reload nginx postfix dovecot php mysql" },
      { label: "Node apps (pm2)", to: "/services", icon: Cpu, hint: "pm2 node nuxt process restart stop start logs port" },
      { label: "Admins", to: "/admins", icon: Users, hint: "users accounts access" },
      { label: "Panel settings", to: "/settings", icon: Settings, hint: "cloudflare token ip mail host" },
      { label: "UI settings", to: "/ui-settings", icon: Palette, hint: "brand theme colours encryption logo" },
      { label: "User guide", to: "/guide", icon: BookOpen, hint: "help documentation how" },
    ],
  },
];

const { api, apis } = usePanelAPI();
const { data: home, refresh } = await useAsyncData("panel-home", () => api(apis.home).catch(() => null), { server: false });
// A panel installed without email (PANEL_MAIL=false) has no Email tools.
const mailOn = computed(() => home.value?.features?.mail !== false);
const groupsRef = computed(() => allGroups.filter((g) => mailOn.value || g.title !== "Email"));

const query = ref("");
const filtered = computed(() => {
  const groups = unref(groupsRef);
  const q = query.value.trim().toLowerCase();
  if (!q) return groups;
  return groups
    .map((g) => ({ ...g, tools: g.tools.filter((t) => `${t.label} ${t.hint} ${g.title}`.toLowerCase().includes(q)) }))
    .filter((g) => g.tools.length);
});

const stateColor = (s: string) =>
  s === "active" ? "bg-emerald-500" : s === "failed" ? "bg-red-500" : "bg-gray-400";
const count = (v: number | null | undefined) => (v ?? "—");
const stats = computed(() => {
  const c = home.value?.counts ?? {};
  return [
    { label: "Sites", value: count(c.sites), to: "/sites", icon: Globe },
    { label: "Certificates", value: count(c.certificates), to: "/certificates", icon: Lock, warn: c.expiring > 0 ? `${c.expiring} expiring` : "" },
    ...(mailOn.value ? [
      { label: "Email domains", value: count(c.domains), to: "/mail/domains", icon: AtSign },
      { label: "Email accounts", value: count(c.accounts), to: "/mail/accounts", icon: Inbox },
      { label: "Mail queue", value: count(c.mail_queue), to: "/mail/queue", icon: Mails, warn: c.mail_queue > 20 ? "backlog" : "" },
    ] : []),
  ];
});

let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => (timer = setInterval(() => refresh(), 60_000)));
onBeforeUnmount(() => timer && clearInterval(timer));
</script>

<template>
  <div class="mx-auto max-w-7xl space-y-6 p-4 sm:p-6">
    <!-- Two-factor reminder -->
    <NuxtLink v-if="home && home.two_factor === false" to="/account/security"
      class="flex items-center gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-amber-900 hover:bg-amber-100 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100">
      <ShieldCheck class="h-6 w-6 shrink-0 text-amber-600" />
      <span><b>Turn on two-factor sign-in.</b> Right now your password alone opens this panel — add an authenticator app or Telegram approval.</span>
      <span class="ms-auto shrink-0 font-semibold">Set it up →</span>
    </NuxtLink>

    <!-- Find functions -->
    <div class="relative">
      <Search class="pointer-events-none absolute start-4 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-400" />
      <input
        v-model="query"
        type="search"
        :placeholder="`Find functions quickly by typing here — e.g. ssl, ${mailOn ? 'mailbox' : 'pm2'}, dns`"
        class="w-full rounded-2xl border border-gray-200 bg-white py-3.5 pe-4 ps-12 text-sm shadow-sm outline-none transition focus:border-primary focus:ring-4 focus:ring-primary/10 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100" />
    </div>

    <!-- Counters -->
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3" :class="mailOn ? 'lg:grid-cols-5' : 'lg:grid-cols-2'">
      <NuxtLink
        v-for="s in stats"
        :key="s.label"
        :to="s.to"
        class="group rounded-2xl border border-gray-200 bg-white p-4 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md dark:border-white/10 dark:bg-gray-900">
        <div class="flex items-center justify-between text-gray-500 dark:text-gray-400">
          <span class="text-xs font-medium uppercase tracking-wide">{{ s.label }}</span>
          <component :is="s.icon" class="h-4 w-4" />
        </div>
        <div class="mt-2 text-2xl font-bold text-gray-900 dark:text-white">{{ s.value }}</div>
        <div v-if="s.warn" class="mt-1 text-xs font-medium text-amber-600">{{ s.warn }}</div>
      </NuxtLink>
    </div>

    <div class="grid gap-6 lg:grid-cols-[1fr_340px]">
      <!-- Tool groups -->
      <div class="space-y-5">
        <section
          v-for="g in filtered"
          :key="g.title"
          class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900">
          <header class="flex items-center gap-3 border-b border-gray-100 px-5 py-3 dark:border-white/10">
            <span :class="['grid h-8 w-8 place-items-center rounded-lg bg-gradient-to-br text-white', g.tone]">
              <component :is="g.icon" class="h-4 w-4" />
            </span>
            <h2 class="font-semibold text-gray-900 dark:text-white">{{ g.title }}</h2>
          </header>
          <div class="grid grid-cols-2 gap-1 p-3 sm:grid-cols-3 xl:grid-cols-5">
            <NuxtLink
              v-for="t in g.tools"
              :key="t.to"
              :to="t.to"
              class="group flex flex-col items-center gap-2 rounded-xl px-2 py-4 text-center transition hover:bg-primary/5">
              <span :class="['grid h-12 w-12 place-items-center rounded-xl bg-gradient-to-br text-white shadow-sm transition group-hover:scale-105', g.tone]">
                <component :is="t.icon" class="h-6 w-6" />
              </span>
              <span class="text-sm font-medium text-gray-700 group-hover:text-primary dark:text-gray-200">{{ t.label }}</span>
            </NuxtLink>
          </div>
        </section>
        <p v-if="!filtered.length" class="rounded-2xl border border-dashed border-gray-300 p-8 text-center text-sm text-gray-500 dark:border-white/10">
          No function matches “{{ query }}”.
        </p>
      </div>

      <!-- Server information -->
      <aside class="space-y-5">
        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-white/10 dark:bg-gray-900">
          <h2 class="mb-3 font-semibold text-gray-900 dark:text-white">Server information</h2>
          <dl class="space-y-2 text-sm">
            <div class="flex justify-between gap-3"><dt class="text-gray-500">Hostname</dt><dd class="font-medium text-gray-900 dark:text-gray-100">{{ home?.server?.hostname ?? "—" }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-gray-500">IP address</dt><dd class="font-mono text-gray-900 dark:text-gray-100">{{ home?.server?.ip ?? "—" }}</dd></div>
            <div v-if="mailOn" class="flex justify-between gap-3"><dt class="text-gray-500">Mail server</dt><dd class="text-gray-900 dark:text-gray-100">{{ home?.server?.mail_host ?? "—" }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-gray-500">System</dt><dd class="truncate text-gray-900 dark:text-gray-100">{{ home?.server?.os ?? "—" }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-gray-500">Panel version</dt><dd class="text-gray-900 dark:text-gray-100">{{ home?.server?.panel_version ?? "—" }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-gray-500">PHP</dt><dd class="text-gray-900 dark:text-gray-100">{{ home?.server?.php ?? "—" }}</dd></div>
            <div class="flex justify-between gap-3">
              <dt class="text-gray-500">Cloudflare DNS</dt>
              <dd>
                <span v-if="home?.cloudflare" class="inline-flex items-center gap-1 text-emerald-600"><Cloud class="h-4 w-4" /> Connected</span>
                <NuxtLink v-else to="/settings" class="text-amber-600 hover:underline">Not connected</NuxtLink>
              </dd>
            </div>
          </dl>
        </section>

        <!-- CPU / memory / disk / uptime, live. -->
        <ServerStatusCard />

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-white/10 dark:bg-gray-900">
          <div class="mb-3 flex items-center justify-between">
            <h2 class="font-semibold text-gray-900 dark:text-white">Services</h2>
            <NuxtLink to="/services" class="text-xs text-primary hover:underline">Manage</NuxtLink>
          </div>
          <p v-if="home?.helper_error" class="rounded-lg bg-amber-50 p-3 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">{{ home.helper_error }}</p>
          <ul class="space-y-2 text-sm">
            <li v-for="s in home?.services ?? []" :key="s.name" class="flex items-center justify-between gap-3">
              <span class="truncate text-gray-700 dark:text-gray-300">{{ s.label }}</span>
              <span class="flex items-center gap-2 text-xs text-gray-500">
                <span :class="['h-2.5 w-2.5 rounded-full', stateColor(s.state)]" />{{ s.state }}
              </span>
            </li>
          </ul>
        </section>

        <section v-if="home?.expiring?.length" class="rounded-2xl border border-amber-200 bg-amber-50 p-5 dark:border-amber-500/30 dark:bg-amber-500/10">
          <h2 class="mb-2 flex items-center gap-2 font-semibold text-amber-900 dark:text-amber-200"><KeyRound class="h-4 w-4" /> Certificates expiring</h2>
          <ul class="space-y-1 text-sm text-amber-900 dark:text-amber-200">
            <li v-for="c in home.expiring" :key="c.name" class="flex justify-between"><span>{{ c.name }}</span><span>{{ c.days_left }} days</span></li>
          </ul>
        </section>

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-white/10 dark:bg-gray-900">
          <div class="mb-3 flex items-center justify-between">
            <h2 class="font-semibold text-gray-900 dark:text-white">Recent activity</h2>
            <NuxtLink to="/activity" class="text-xs text-primary hover:underline">All</NuxtLink>
          </div>
          <p v-if="!home?.recent?.length" class="text-sm text-gray-500">Nothing yet.</p>
          <ul class="space-y-2 text-sm">
            <li v-for="(r, i) in home?.recent ?? []" :key="i" class="flex items-start gap-2">
              <span :class="['mt-1.5 h-2 w-2 shrink-0 rounded-full', r.success ? 'bg-emerald-500' : 'bg-red-500']" />
              <span class="min-w-0">
                <span class="font-medium text-gray-800 dark:text-gray-200">{{ r.action }}</span>
                <span v-if="r.subject" class="text-gray-500"> · {{ r.subject }}</span>
                <span class="block text-xs text-gray-400">{{ r.admin }} · {{ r.at }}</span>
              </span>
            </li>
          </ul>
        </section>
      </aside>
    </div>
  </div>
</template>
