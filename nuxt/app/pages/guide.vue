<script setup lang="ts">
import { BookOpen, HelpCircle, Lightbulb } from "lucide-vue-next";
import guide from "~/guide/en.json";

useHead({ title: "User guide" });
const failed = ref<Record<string, boolean>>({});

// A panel installed without email (PANEL_MAIL=false) leaves out the email sections.
const MAIL_SECTIONS = ["mail-dns-check", "mail-domain", "webmail", "mail-accounts", "forwarders", "queue", "mail-service"];
const { api, apis } = usePanelAPI();
const { data: home } = await useAsyncData("panel-home", () => api(apis.home).catch(() => null), { server: false });
const sections = computed(() => home.value?.features?.mail === false
  ? guide.sections.filter((s) => !MAIL_SECTIONS.includes(s.id)) : guide.sections);
const faq = computed(() => home.value?.features?.mail === false
  ? guide.faq.filter((f) => !/mail|webmail|roundcube/i.test(f.q)) : guide.faq);
</script>

<template>
  <div class="mx-auto max-w-5xl space-y-8 p-4 sm:p-6">
    <header class="rounded-2xl bg-gradient-to-br from-blue-600 to-indigo-700 p-6 text-white shadow">
      <h1 class="flex items-center gap-3 text-2xl font-extrabold"><BookOpen class="h-7 w-7" /> {{ guide.title }}</h1>
      <p class="mt-2 max-w-3xl text-blue-100">{{ guide.intro }}</p>
      <nav class="mt-4 flex flex-wrap gap-2">
        <a v-for="s in sections" :key="s.id" :href="`#${s.id}`" class="rounded-full bg-white/15 px-3 py-1 text-sm hover:bg-white/25">{{ s.title }}</a>
        <a href="#faq" class="rounded-full bg-white/15 px-3 py-1 text-sm hover:bg-white/25">FAQ</a>
      </nav>
    </header>

    <section
      v-for="(s, i) in sections"
      :id="s.id"
      :key="s.id"
      class="scroll-mt-6 overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900">
      <div class="p-6">
        <h2 class="text-xl font-bold text-gray-900 dark:text-white">{{ i + 1 }}. {{ s.title }}</h2>
        <ol class="mt-4 list-decimal space-y-2 ps-6 text-gray-700 dark:text-gray-300">
          <li v-for="(step, j) in s.steps" :key="j">{{ step }}</li>
        </ol>
        <div v-if="s.tips?.length" class="mt-5 rounded-xl bg-blue-50 p-4 dark:bg-blue-500/10">
          <p class="mb-2 flex items-center gap-2 text-sm font-semibold text-blue-800 dark:text-blue-300"><Lightbulb class="h-4 w-4" /> Tips</p>
          <ul class="list-disc space-y-1 ps-6 text-sm text-blue-900 dark:text-blue-200">
            <li v-for="(tip, j) in s.tips" :key="j">{{ tip }}</li>
          </ul>
        </div>
      </div>
      <img
        v-if="s.image && !failed[s.id]"
        :src="`/guide/${s.image}`"
        :alt="s.title"
        loading="lazy"
        class="w-full border-t border-gray-100 dark:border-white/10"
        @error="failed[s.id] = true" />
      <img
        v-if="s.image2 && !failed[s.id + '-2']"
        :src="`/guide/${s.image2}`"
        :alt="s.title"
        loading="lazy"
        class="w-full border-t border-gray-100 dark:border-white/10"
        @error="failed[s.id + '-2'] = true" />
    </section>

    <section id="faq" class="scroll-mt-6 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-gray-900">
      <h2 class="flex items-center gap-2 text-xl font-bold text-gray-900 dark:text-white"><HelpCircle class="h-5 w-5" /> FAQ</h2>
      <details v-for="(f, i) in faq" :key="i" class="group mt-3 rounded-xl border border-gray-100 p-4 dark:border-white/10">
        <summary class="cursor-pointer font-medium text-gray-900 dark:text-gray-100">{{ f.q }}</summary>
        <p class="mt-2 text-gray-700 dark:text-gray-300">{{ f.a }}</p>
      </details>
    </section>
  </div>
</template>
