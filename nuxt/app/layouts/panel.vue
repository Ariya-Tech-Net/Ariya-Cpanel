<script setup lang="ts">
import { BookOpen, LogOut } from "lucide-vue-next";

// The shell. The nav comes from the session request, the screens from the API;
// this layout owns only the session and the profile-menu controls.
const auth = usePanelAuth();
const config = useRuntimeConfig().public as any;
const platform = usePlatform();

await useAsyncData("panel-session", () => auth.fetchSession().catch(() => null));

const user = computed(() => ({
  name: auth.admin?.name ?? "Admin",
  email: auth.admin?.email ?? "",
  avatar: "/favicon.svg",
}));

async function logout() {
  await auth.logout();
  await navigateTo("/login");
}
</script>

<template>
  <DuiSidebar
    variant="panel"
    :nav="auth.sidebar?.nav ?? []"
    :home="auth.sidebar?.home ?? '/'"
    :brand-name="platform.name.value || config.appName"
    logo="/favicon.svg"
    :user="user"
    menu-label="Menu"
    collapse-cookie="panel_sidebar_collapsed">
    <template #profile-menu>
      <div class="mt-3 flex items-center gap-2 border-t border-gray-100 pt-3 dark:border-white/10">
        <span class="flex-1 text-sm text-gray-500 dark:text-gray-400">Theme</span>
        <DuiDarkModeToggle />
      </div>
      <NuxtLink
        to="/guide"
        class="mt-2 flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-white/5">
        <BookOpen class="h-5 w-5 shrink-0" />
        User guide
      </NuxtLink>
      <button
        class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium text-red-600 transition hover:bg-red-500/10"
        @click="logout">
        <LogOut class="h-5 w-5 shrink-0" />
        Sign out
      </button>
    </template>

    <UpdateBanner />
    <slot />
  </DuiSidebar>
</template>
