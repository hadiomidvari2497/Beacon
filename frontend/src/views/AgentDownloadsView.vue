<script setup lang="ts">
import { ref } from 'vue'
import Button from 'primevue/button'
import { downloadApiFile } from '@/composables/useAuth'
import { useLocale } from '@/composables/useLocale'

const { t } = useLocale()
const downloading = ref('')
const error = ref('')
const copied = ref(false)

async function download(file: string) {
  downloading.value = file
  error.value = ''
  try {
    await downloadApiFile(`/api/agents/download/${file}`, file)
  } catch {
    error.value = t('agents.downloadError')
  } finally {
    downloading.value = ''
  }
}

async function copyCommand() {
  const command = 'sudo bash ./install.sh --url https://BEACON_HOST --device-id DEVICE_ID --token DEVICE_TOKEN'
  try {
    await navigator.clipboard.writeText(command)
    copied.value = true
  } catch {
    error.value = t('agents.downloadError')
  }
}
</script>

<template>
  <div class="space-y-6">
    <div>
      <h2 class="text-2xl font-bold">{{ t('agents.title') }}</h2>
      <p class="mt-1 text-(--app-muted)">{{ t('agents.subtitle') }}</p>
    </div>

    <div v-if="error" class="rounded-lg border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-600 dark:text-red-300" role="alert">
      {{ error }}
    </div>

    <section class="panel space-y-4 p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="flex items-start gap-3">
          <div class="flex size-12 items-center justify-center rounded-xl bg-(--p-surface-100) text-2xl dark:bg-(--p-surface-800)" aria-hidden="true">
            <i class="pi pi-server" />
          </div>
          <div>
            <h3 class="text-lg font-semibold">{{ t('agents.ubuntu.title') }}</h3>
            <p class="mt-1 max-w-3xl text-sm text-(--app-muted)">{{ t('agents.ubuntu.description') }}</p>
          </div>
        </div>
        <span class="rounded-full bg-emerald-500/10 px-3 py-1 text-xs font-medium text-emerald-700 dark:text-emerald-300">{{ t('agents.ready') }}</span>
      </div>

      <p class="text-sm text-(--app-muted)">{{ t('agents.ubuntu.requirements') }}</p>

      <div class="flex flex-wrap gap-2">
        <Button :label="t('agents.downloadInstaller')" icon="pi pi-download" :loading="downloading === 'install.sh'" :disabled="!!downloading" @click="download('install.sh')" />
        <Button :label="t('agents.downloadService')" icon="pi pi-download" severity="secondary" outlined :loading="downloading === 'beacon-agent.sh'" :disabled="!!downloading" @click="download('beacon-agent.sh')" />
        <Button :label="t('agents.downloadUninstaller')" icon="pi pi-download" severity="secondary" outlined :loading="downloading === 'uninstall.sh'" :disabled="!!downloading" @click="download('uninstall.sh')" />
      </div>
    </section>

    <section class="panel space-y-4 p-5">
      <h3 class="text-lg font-semibold">{{ t('agents.installTitle') }}</h3>
      <ol class="list-inside list-decimal space-y-2 text-sm text-(--app-muted)">
        <li>{{ t('agents.installStep1') }}</li>
        <li>{{ t('agents.installStep2') }}</li>
        <li>{{ t('agents.installStep3') }}</li>
      </ol>
      <div class="rounded-lg border border-(--app-border) bg-(--app-panel) p-3">
        <code dir="ltr" class="block overflow-x-auto whitespace-nowrap text-xs">sudo bash ./install.sh --url https://BEACON_HOST --device-id DEVICE_ID --token DEVICE_TOKEN</code>
        <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
          <p class="text-xs text-(--app-muted)">{{ t('agents.commandNote') }}</p>
          <Button :label="copied ? t('agents.copied') : t('agents.copyCommand')" icon="pi pi-copy" severity="secondary" text size="small" @click="copyCommand" />
        </div>
      </div>
    </section>

    <section class="panel space-y-4 p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h3 class="text-lg font-semibold">{{ t('agents.windows.title') }}</h3>
          <p class="mt-1 max-w-3xl text-sm text-(--app-muted)">{{ t('agents.windows.description') }}</p>
        </div>
        <span class="rounded-full bg-emerald-500/10 px-3 py-1 text-xs font-medium text-emerald-700 dark:text-emerald-300">{{ t('agents.ready') }}</span>
      </div>
      <div class="flex flex-wrap gap-2">
        <Button :label="t('agents.windows.downloadInstaller')" icon="pi pi-download" :loading="downloading === 'BeaconAgentSetup.exe'" :disabled="!!downloading" @click="download('BeaconAgentSetup.exe')" />
      </div>
      <ol class="list-inside list-decimal space-y-2 text-sm text-(--app-muted)">
        <li>{{ t('agents.windows.step1') }}</li>
        <li>{{ t('agents.windows.step2') }}</li>
        <li>{{ t('agents.windows.step3') }}</li>
      </ol>
      <div class="rounded-lg border border-(--app-border) bg-(--app-panel) p-3">
        <p class="mb-2 text-xs font-semibold">{{ t('agents.windows.silentTitle') }}</p>
        <code dir="ltr" class="block overflow-x-auto whitespace-nowrap text-xs">BeaconAgentSetup.exe /S /SERVER=beacon.example.com</code>
      </div>
      <p class="text-xs text-(--app-muted)">{{ t('agents.windows.installNote') }}</p>
    </section>

    <section class="panel space-y-2 p-5">
      <h3 class="font-semibold">{{ t('agents.esxi.title') }}</h3>
      <p class="text-sm text-(--app-muted)">{{ t('agents.esxi.description') }}</p>
    </section>
  </div>
</template>
