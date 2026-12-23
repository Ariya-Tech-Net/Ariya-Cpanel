<script setup lang="ts">
import BaseInput from "@ariyatech/dynamic-ui/components/form/BaseInput.vue";
import BaseButton from "@ariyatech/dynamic-ui/components/form/BaseButton.vue";
import BaseErrorMessage from "@ariyatech/dynamic-ui/components/base/BaseErrorMessage.vue";
import { Globe, Lock, Mail, Server } from "lucide-vue-next";

useHead({ title: "Sign in" });
const config = useRuntimeConfig().public as any;
const platform = usePlatform();
const appName = computed(() => platform.name.value || config.appName);

const auth = usePanelAuth();
const email = ref("");
const password = ref("");
const loading = ref(false);
const errors = ref<Record<string, string>>({});

async function submit() {
  errors.value = {};
  loading.value = true;
  const result = await auth.login(email.value, password.value);
  loading.value = false;
  if (result === true) return navigateTo("/");
  errors.value = result && Object.keys(result).length ? result : { general: "Sign-in failed. Is the API reachable?" };
}
</script>

<template>
  <main class="grid min-h-screen lg:grid-cols-2">
    <section class="relative hidden overflow-hidden bg-gradient-to-br from-blue-700 via-blue-600 to-indigo-700 p-12 text-white lg:flex lg:flex-col lg:justify-between">
      <div class="flex items-center gap-3 text-xl font-bold">
        <img src="/favicon.svg" alt="" class="h-10 w-10 rounded-xl bg-white/10" />
        {{ appName }}
      </div>
      <div class="space-y-6">
        <h1 class="text-4xl font-extrabold leading-tight">Your server,<br />one control panel.</h1>
        <ul class="space-y-3 text-blue-100">
          <li class="flex items-center gap-3"><Globe class="h-5 w-5" /> Sites and nginx virtual hosts</li>
          <li class="flex items-center gap-3"><Lock class="h-5 w-5" /> Free Let's Encrypt SSL</li>
          <li class="flex items-center gap-3"><Mail class="h-5 w-5" /> Email domains, accounts and DNS records</li>
          <li class="flex items-center gap-3"><Server class="h-5 w-5" /> Services and mail queue</li>
        </ul>
      </div>
      <p class="text-sm text-blue-200">Ariya Tech</p>
    </section>

    <section class="flex items-center justify-center bg-gray-50 px-4 py-12 dark:bg-gray-950">
      <form class="card w-full max-w-md space-y-6 shadow-xl" @submit.prevent="submit">
        <div>
          <h2 class="text-2xl font-extrabold text-gray-900 dark:text-white">Sign in</h2>
          <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Use your panel admin account.</p>
        </div>
        <BaseInput v-model="email" :error="errors.email" label="Email" type="email" name="email" />
        <BaseInput v-model="password" :error="errors.password" label="Password" type="password" name="password" />
        <BaseErrorMessage :message="errors.general" />
        <BaseButton type="submit" full-width :disabled="loading" :is-loading="loading">Sign in</BaseButton>
      </form>
    </section>
  </main>
</template>
