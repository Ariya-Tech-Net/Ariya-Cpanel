<script setup lang="ts">
import BaseInput from "@ariyatech/dynamic-ui/components/form/BaseInput.vue";
import BaseButton from "@ariyatech/dynamic-ui/components/form/BaseButton.vue";
import BaseErrorMessage from "@ariyatech/dynamic-ui/components/base/BaseErrorMessage.vue";
import { Globe, Lock, Mail, Send, Server, ShieldCheck } from "lucide-vue-next";

useHead({ title: "Sign in" });
const config = useRuntimeConfig().public as any;
const platform = usePlatform();
const appName = computed(() => platform.name.value || config.appName);

const auth = usePanelAuth();
const email = ref("");
const password = ref("");
const loading = ref(false);
const errors = ref<Record<string, string>>({});

// Two-factor step
const challenge = ref<string | null>(null);
const methods = ref<string[]>([]);
const code = ref("");
const useRecovery = ref(false);
let poll: ReturnType<typeof setInterval> | undefined;

async function submit() {
  errors.value = {};
  loading.value = true;
  const result: any = await auth.login(email.value, password.value);
  loading.value = false;
  if (result === true) return navigateTo("/");
  if (result?.two_factor) {
    challenge.value = result.challenge;
    methods.value = result.methods;
    if (result.methods.includes("telegram")) poll = setInterval(waitForTelegram, 2000);
    return;
  }
  errors.value = result && Object.keys(result).length ? result : { general: "Sign-in failed. Is the API reachable?" };
}

async function verify() {
  if (!challenge.value) return;
  errors.value = {};
  loading.value = true;
  const result = await auth.twoFactor(challenge.value, code.value);
  loading.value = false;
  if (result === true) return done();
  if (result !== "pending") errors.value = result;
  if (errors.value.code?.includes("password again")) back();
}

async function waitForTelegram() {
  if (!challenge.value) return;
  const result = await auth.twoFactor(challenge.value);
  if (result === true) return done();
  if (result !== "pending") {
    errors.value = result;
    back();
  }
}

function done() {
  clearInterval(poll);
  return navigateTo("/");
}

function back() {
  clearInterval(poll);
  challenge.value = null;
  code.value = "";
  password.value = "";
}
onBeforeUnmount(() => clearInterval(poll));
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
      <form v-if="challenge" class="card w-full max-w-md space-y-6 shadow-xl" @submit.prevent="verify">
        <div>
          <h2 class="flex items-center gap-2 text-2xl font-extrabold text-gray-900 dark:text-white"><ShieldCheck class="h-6 w-6 text-emerald-600" /> Two-factor sign-in</h2>
          <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">One more step for {{ email }}.</p>
        </div>
        <div v-if="methods.includes('telegram')" class="flex items-start gap-3 rounded-xl bg-sky-50 p-4 text-sm text-sky-900 dark:bg-sky-950 dark:text-sky-100">
          <Send class="mt-0.5 h-5 w-5 shrink-0 animate-pulse" />
          <div><b>Check Telegram.</b> Tap <b>Approve</b> on the sign-in request the bot just sent you. This page continues by itself.</div>
        </div>
        <template v-if="methods.includes('totp')">
          <BaseInput v-model="code" :error="errors.code" :label="useRecovery ? 'Recovery code' : 'Code from your authenticator app'"
            :placeholder="useRecovery ? 'xxxxx-xxxxx' : '123456'" name="code" :type="useRecovery ? 'text' : 'text'" autocomplete="one-time-code" inputmode="numeric" />
          <button type="button" class="text-sm font-medium text-blue-600 hover:underline" @click="useRecovery = !useRecovery; code = ''">
            {{ useRecovery ? "Use the authenticator app" : "Lost your phone? Use a recovery code" }}
          </button>
        </template>
        <BaseErrorMessage v-else :message="errors.code" />
        <BaseErrorMessage :message="errors.general" />
        <BaseButton v-if="methods.includes('totp')" type="submit" full-width :disabled="loading || !code" :is-loading="loading">Verify</BaseButton>
        <button type="button" class="w-full text-center text-sm text-gray-500 hover:underline" @click="back">← Back</button>
      </form>
      <form v-else class="card w-full max-w-md space-y-6 shadow-xl" @submit.prevent="submit">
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
