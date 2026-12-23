<script setup lang="ts">
import AppSplash from "@ariyatech/dynamic-ui/components/base/AppSplash.vue";

const config = useRuntimeConfig().public as any;
const platform = usePlatform();
const appName = computed(() => platform.name.value || config.appName);

// The host owns <html class="dark"> (dynamic-ui Getting Started §6).
const { isDark } = useDark();
useHead({
  titleTemplate: (t) => (t ? `${t} — ${appName.value}` : appName.value),
  htmlAttrs: { lang: "en", class: computed(() => (isDark.value ? "dark" : "")) },
});

// One boot splash at the root; it clears once the app has mounted.
const booting = useState("app-booting", () => true);
onMounted(async () => {
  await nextTick();
  booting.value = false;
});
</script>

<template>
  <NuxtLoadingIndicator :height="3" color="#2563eb" />
  <AppSplash v-if="booting" tone="panel" :app-name="appName" logo="/favicon.svg" />
  <NuxtLayout>
    <NuxtPage />
  </NuxtLayout>
</template>
