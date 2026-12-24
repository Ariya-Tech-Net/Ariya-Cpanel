<script setup lang="ts">
import BaseInput from "@ariyatech/dynamic-ui/components/form/BaseInput.vue";
import BaseButton from "@ariyatech/dynamic-ui/components/form/BaseButton.vue";
import BaseErrorMessage from "@ariyatech/dynamic-ui/components/base/BaseErrorMessage.vue";
import { extractLaravelErrors } from "@ariyatech/dynamic-ui/utils/extractLaravelErrors";
import { CheckCircle2, Copy, KeyRound, Send, ShieldAlert, ShieldCheck, Smartphone } from "lucide-vue-next";

useHead({ title: "Your security" });
const { api } = usePanelAPI();
const { data: state, refresh } = await useAsyncData("account-security", () => api("account/security").catch(() => null), { server: false });

const errors = ref<Record<string, string>>({});
const notice = ref("");
const busy = ref(false);

// Authenticator app setup
const setup = ref<{ secret: string; uri: string; qr: string } | null>(null);
const code = ref("");
const recoveryCodes = ref<string[]>([]);
// Actions that need the password again
const confirmFor = ref<"" | "disable" | "recovery" | "telegram-off">("");
const password = ref("");

async function call(fn: () => Promise<any>) {
  errors.value = {};
  notice.value = "";
  busy.value = true;
  try {
    const res = await fn();
    if (res?.message) notice.value = res.message;
    if (res?.recovery_codes) recoveryCodes.value = res.recovery_codes;
    await refresh();
    return res;
  } catch (e: any) {
    errors.value = extractLaravelErrors(e);
  } finally {
    busy.value = false;
  }
}

const startSetup = () => call(async () => { setup.value = await api("account/security/totp", { method: "POST" }); recoveryCodes.value = []; });
const confirmSetup = () => call(async () => {
  const res = await api("account/security/totp/confirm", { method: "POST", body: { code: code.value } });
  setup.value = null;
  code.value = "";
  return res;
});
const setTelegram = (enabled: boolean) => enabled
  ? call(() => api("account/security/telegram", { method: "PUT", body: { enabled: true } }))
  : (confirmFor.value = "telegram-off");

async function confirmPassword() {
  const action = confirmFor.value;
  const body = { password: password.value };
  const res = await call(() => action === "disable" ? api("account/security/totp/disable", { method: "POST", body })
    : action === "recovery" ? api("account/security/recovery", { method: "POST", body })
    : api("account/security/telegram", { method: "PUT", body: { ...body, enabled: false } }));
  if (res) {
    confirmFor.value = "";
    password.value = "";
  }
}

const copied = ref(false);
async function copyCodes() {
  await navigator.clipboard?.writeText(recoveryCodes.value.join("\n"));
  copied.value = true;
  setTimeout(() => (copied.value = false), 2000);
}
</script>

<template>
  <div class="mx-auto max-w-4xl space-y-6 p-4 sm:p-6">
    <header class="flex items-start gap-4">
      <div class="rounded-2xl p-3" :class="state?.enabled ? 'bg-emerald-50 text-emerald-600 dark:bg-emerald-950' : 'bg-amber-50 text-amber-600 dark:bg-amber-950'">
        <ShieldCheck v-if="state?.enabled" class="h-8 w-8" /><ShieldAlert v-else class="h-8 w-8" />
      </div>
      <div>
        <h1 class="text-2xl font-extrabold text-gray-900 dark:text-white">Your security</h1>
        <p class="mt-1 text-gray-500 dark:text-gray-400">
          {{ state?.enabled ? "Two-factor sign-in is on: a password alone cannot open your account." : "Two-factor sign-in is off: anyone with your password can sign in. Turn on at least one method below." }}
        </p>
      </div>
    </header>

    <div v-if="notice" class="flex items-center gap-2 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200"><CheckCircle2 class="h-4 w-4" /> {{ notice }}</div>
    <BaseErrorMessage :message="errors.general || errors.message" />

    <!-- Recovery codes, shown once -->
    <section v-if="recoveryCodes.length" class="card space-y-4 border-2 border-amber-300 dark:border-amber-700">
      <h2 class="flex items-center gap-2 text-lg font-bold text-gray-900 dark:text-gray-100"><KeyRound class="h-5 w-5 text-amber-600" /> Save your recovery codes</h2>
      <p class="text-sm text-gray-600 dark:text-gray-300">Each one signs you in once if you lose your phone. They are shown only now: keep them in your password manager.</p>
      <div class="grid grid-cols-2 gap-2 rounded-xl bg-gray-50 p-4 font-mono text-sm dark:bg-gray-900 sm:grid-cols-4">
        <span v-for="c in recoveryCodes" :key="c">{{ c }}</span>
      </div>
      <BaseButton variant="secondary" @click="copyCodes"><Copy class="me-2 h-4 w-4" /> {{ copied ? "Copied" : "Copy all" }}</BaseButton>
    </section>

    <!-- Authenticator app -->
    <section class="card space-y-4">
      <div class="flex items-start justify-between gap-4">
        <div>
          <h2 class="flex items-center gap-2 text-lg font-bold text-gray-900 dark:text-gray-100"><Smartphone class="h-5 w-5 text-blue-600" /> Authenticator app</h2>
          <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">A 6-digit code from Google Authenticator, Microsoft Authenticator, 1Password, Bitwarden or any TOTP app.</p>
        </div>
        <span class="shrink-0 rounded-full px-3 py-1 text-xs font-semibold" :class="state?.totp ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300'">{{ state?.totp ? "On" : "Off" }}</span>
      </div>

      <template v-if="setup">
        <div class="grid gap-6 sm:grid-cols-[220px_1fr]">
          <div class="rounded-xl bg-white p-2 shadow-sm ring-1 ring-gray-100" v-html="setup.qr" />
          <div class="space-y-3 text-sm text-gray-700 dark:text-gray-300">
            <p><b>1.</b> Scan the code with your app. Can't scan? Enter this key:</p>
            <code class="block rounded-lg bg-gray-50 p-3 text-base tracking-wider dark:bg-gray-900">{{ setup.secret }}</code>
            <p><b>2.</b> Type the 6-digit code the app shows:</p>
            <form class="flex items-start gap-2" @submit.prevent="confirmSetup">
              <BaseInput v-model="code" :error="errors.code" name="code" placeholder="123456" inputmode="numeric" autocomplete="one-time-code" class="max-w-[180px]" />
              <BaseButton type="submit" :disabled="busy || code.length < 6" :is-loading="busy">Turn on</BaseButton>
            </form>
            <button class="text-gray-500 hover:underline dark:text-gray-400" @click="setup = null">Cancel</button>
          </div>
        </div>
      </template>
      <div v-else class="flex flex-wrap gap-2">
        <BaseButton v-if="!state?.totp" :is-loading="busy" @click="startSetup">Set up the authenticator app</BaseButton>
        <template v-else>
          <span class="self-center text-sm text-gray-500 dark:text-gray-400">{{ state.recovery_left }} recovery codes left.</span>
          <BaseButton variant="secondary" @click="confirmFor = 'recovery'">New recovery codes</BaseButton>
          <BaseButton variant="danger" @click="confirmFor = 'disable'">Turn off</BaseButton>
        </template>
      </div>
    </section>

    <!-- Telegram approval -->
    <section class="card space-y-4">
      <div class="flex items-start justify-between gap-4">
        <div>
          <h2 class="flex items-center gap-2 text-lg font-bold text-gray-900 dark:text-gray-100"><Send class="h-5 w-5 text-sky-500" /> Approve on Telegram</h2>
          <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Each sign-in waits until you tap <b>Approve</b> in your linked Telegram chat. You can also <b>Deny</b> one you did not start.</p>
        </div>
        <span class="shrink-0 rounded-full px-3 py-1 text-xs font-semibold" :class="state?.telegram_approve ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300'">{{ state?.telegram_approve ? "On" : "Off" }}</span>
      </div>
      <p v-if="!state?.telegram_configured" class="text-sm text-gray-500 dark:text-gray-400">The Telegram bot is not connected yet: <NuxtLink to="/settings" class="text-blue-600 hover:underline dark:text-blue-400">add its token in Panel settings</NuxtLink>.</p>
      <p v-else-if="!state?.telegram_linked" class="text-sm text-gray-500 dark:text-gray-400">Your Telegram is not linked: <NuxtLink to="/telegram" class="text-blue-600 hover:underline dark:text-blue-400">Settings → Telegram bot → Link my Telegram</NuxtLink>.</p>
      <div v-else class="flex flex-wrap items-center gap-3">
        <span class="text-sm text-gray-600 dark:text-gray-300">Linked to {{ state.telegram_name || "your chat" }}.</span>
        <BaseButton v-if="!state.telegram_approve" :is-loading="busy" @click="setTelegram(true)">Turn on</BaseButton>
        <BaseButton v-else variant="danger" @click="setTelegram(false)">Turn off</BaseButton>
      </div>
      <BaseErrorMessage :message="errors.enabled" />
    </section>

    <!-- Password check for turning things off -->
    <section v-if="confirmFor" class="card space-y-4 border-2 border-blue-200 dark:border-blue-800">
      <h2 class="text-lg font-bold text-gray-900 dark:text-gray-100">Confirm with your password</h2>
      <form class="flex flex-wrap items-start gap-2" @submit.prevent="confirmPassword">
        <BaseInput v-model="password" :error="errors.password" type="password" name="password" label="Password" class="min-w-[260px]" />
        <BaseButton type="submit" class="mt-6" :disabled="busy || !password" :is-loading="busy">Confirm</BaseButton>
        <BaseButton type="button" variant="secondary" class="mt-6" @click="confirmFor = ''; password = ''">Cancel</BaseButton>
      </form>
    </section>
  </div>
</template>
