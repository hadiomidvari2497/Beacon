<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import Drawer from 'primevue/drawer'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import InputText from 'primevue/inputtext'
import Menu from 'primevue/menu'
import Select from 'primevue/select'
import Textarea from 'primevue/textarea'
import { useConfirm } from 'primevue/useconfirm'
import { useToast } from 'primevue/usetoast'
import EmptyState from '@/components/EmptyState.vue'
import PageHeader from '@/components/PageHeader.vue'
import StatusTag from '@/components/StatusTag.vue'
import { ApiError, apiRequest } from '@/composables/useAuth'
import { useLocale } from '@/composables/useLocale'
import { fetchAllDevices } from '@/lib/devices'
import type { MessageKey } from '@/i18n/messages'
import type { DeviceRow, DeviceStatus, SourceRow } from '@/types'

const { t, n, ago, dir } = useLocale()
const toast = useToast()
const confirm = useConfirm()

const rows = ref<DeviceRow[]>([])
const loading = ref(true)
const pageError = ref('')
const search = ref('')
const statusFilter = ref<DeviceStatus | 'all'>('all')

const statusFilters: (DeviceStatus | 'all')[] = ['all', 'unapproved', 'online', 'offline', 'pending', 'disabled']
const counts = computed(() => {
  const result: Record<string, number> = { all: rows.value.length, online: 0, offline: 0, pending: 0, disabled: 0, unapproved: 0 }
  for (const row of rows.value) result[row.status] = (result[row.status] ?? 0) + 1
  return result
})

const filtered = computed(() => {
  const needle = search.value.trim().toLowerCase()
  return rows.value.filter((row) => {
    if (statusFilter.value !== 'all' && row.status !== statusFilter.value) return false
    if (!needle) return true
    return [row.name, row.hostname, row.ip_address, row.platform].some((value) => value?.toLowerCase().includes(needle))
  })
})

function problem(cause: unknown, fallback: MessageKey): string {
  if (cause instanceof ApiError && cause.status === 403) return t('dev.error.permission')
  return cause instanceof Error && cause.message ? cause.message : t(fallback)
}

function fail(cause: unknown) {
  toast.add({ severity: 'error', summary: t('common.error'), detail: problem(cause, 'dev.toast.failed'), life: 6000 })
}

async function load() {
  loading.value = true
  pageError.value = ''
  try {
    rows.value = await fetchAllDevices()
  } catch (cause) {
    pageError.value = problem(cause, 'dev.loadError')
  } finally {
    loading.value = false
  }
}

// ----- add device -----
const deviceDialog = ref(false)
const saving = ref(false)
const form = reactive({ name: '', hostname: '', ip_address: '', platform: 'Linux', availability_method: 'agent' as 'agent' | 'icmp', createSyslog: true })
const fieldErrors = ref<Record<string, string>>({})
const availabilityOptions = computed(() => [
  { label: t('dev.form.agentCheck'), value: 'agent' },
  { label: t('dev.form.icmpCheck'), value: 'icmp' },
])
const ipRequired = computed(() => form.createSyslog || form.availability_method === 'icmp')
const platformSuggestions = ['Linux', 'Windows Server', 'Cisco IOS', 'MikroTik RouterOS', 'FortiGate', 'Juniper', 'Ubiquiti', 'pfSense']

function openDeviceDialog() {
  Object.assign(form, { name: '', hostname: '', ip_address: '', platform: 'Linux', availability_method: 'agent', createSyslog: true })
  fieldErrors.value = {}
  deviceDialog.value = true
}

function applyErrors(cause: unknown): boolean {
  if (cause instanceof ApiError && cause.status === 422 && cause.errors) {
    fieldErrors.value = Object.fromEntries(Object.entries(cause.errors).map(([field, messages]) => [field, messages[0] ?? '']))
    return true
  }
  return false
}

// ----- one-time token reveal (create and rotate) -----
const tokenDialog = ref(false)
const tokenValue = ref('')
const tokenRotated = ref(false)
const tokenCopied = ref(false)
/** Set only right after creating a device, so the token dialog can offer SSH installation for that device. */
const createdDevice = ref<{ id: number; host: string } | null>(null)

function showToken(token: string, rotated: boolean) {
  tokenValue.value = token
  tokenRotated.value = rotated
  tokenCopied.value = false
  tokenDialog.value = true
}

async function copyToken() {
  try {
    await navigator.clipboard.writeText(tokenValue.value)
    tokenCopied.value = true
  } catch {
    toast.add({ severity: 'warn', summary: t('common.copy'), detail: t('dev.token.help'), life: 5000 })
  }
}

function closeToken() {
  tokenDialog.value = false
  tokenValue.value = ''
  createdDevice.value = null
}

async function submitDevice() {
  if (saving.value) return
  saving.value = true
  fieldErrors.value = {}
  try {
    const result = await apiRequest<{ data: DeviceRow; agent_token: string }>('/api/devices', {
      method: 'POST',
      body: JSON.stringify({
        name: form.name.trim(),
        hostname: form.hostname.trim() || null,
        ip_address: form.ip_address.trim() || null,
        platform: form.platform.trim(),
        availability_method: form.availability_method,
      }),
    })
    let sourceFailed = false
    if (form.createSyslog) {
      try {
        await apiRequest(`/api/devices/${result.data.id}/sources`, {
          method: 'POST',
          body: JSON.stringify({ name: 'Syslog', type: 'syslog', status: 'active' }),
        })
      } catch {
        sourceFailed = true
      }
    }
    deviceDialog.value = false
    toast.add({ severity: 'success', summary: t('dev.toast.created', { name: result.data.name }), life: 3500 })
    if (sourceFailed) toast.add({ severity: 'warn', summary: t('dev.toast.sourceFailed'), life: 8000 })
    createdDevice.value = { id: result.data.id, host: form.ip_address.trim() || form.hostname.trim() }
    showToken(result.agent_token, false)
    await load()
  } catch (cause) {
    if (!applyErrors(cause)) fail(cause)
  } finally {
    saving.value = false
  }
}

// ----- install the agent over SSH (right after creating a device) -----
type SshAuth = 'password' | 'private_key'
const sshDialog = ref(false)
const sshForm = reactive({ host: '', port: '22', username: 'root', auth_type: 'password' as SshAuth, password: '', private_key: '', passphrase: '' })
const sshFingerprint = ref('')
const sshTrusted = ref(false)
const sshError = ref('')
const sshTesting = ref(false)
const sshInstalling = ref(false)
const sshAuthOptions = computed(() => [
  { label: t('dev.ssh.password'), value: 'password' },
  { label: t('dev.ssh.privateKey'), value: 'private_key' },
])

function openSshDialog() {
  if (!createdDevice.value) return
  Object.assign(sshForm, { host: createdDevice.value.host, port: '22', username: 'root', auth_type: 'password', password: '', private_key: '', passphrase: '' })
  sshFingerprint.value = ''
  sshTrusted.value = false
  sshError.value = ''
  sshDialog.value = true
}

/** Credentials are wiped as soon as the dialog closes; they never outlive the operation. */
function closeSshDialog() {
  sshDialog.value = false
  Object.assign(sshForm, { password: '', private_key: '', passphrase: '' })
  sshFingerprint.value = ''
  sshTrusted.value = false
}

function sshCredentials() {
  const keyAuth = sshForm.auth_type === 'private_key'
  return {
    host: sshForm.host.trim(),
    port: sshForm.port,
    username: sshForm.username.trim(),
    auth_type: sshForm.auth_type,
    password: keyAuth ? undefined : sshForm.password,
    private_key: keyAuth ? sshForm.private_key : undefined,
    passphrase: keyAuth ? sshForm.passphrase || undefined : undefined,
  }
}

async function testSsh() {
  if (!createdDevice.value || sshTesting.value) return
  sshTesting.value = true
  sshError.value = ''
  sshFingerprint.value = ''
  sshTrusted.value = false
  try {
    const result = await apiRequest<{ host_key_fingerprint: string }>(`/api/devices/${createdDevice.value.id}/ssh/test`, {
      method: 'POST',
      body: JSON.stringify(sshCredentials()),
    })
    sshFingerprint.value = result.host_key_fingerprint
  } catch (cause) {
    sshError.value = problem(cause, 'dev.ssh.error')
  } finally {
    sshTesting.value = false
  }
}

async function installOverSsh() {
  if (!createdDevice.value || !sshFingerprint.value || !sshTrusted.value || sshInstalling.value) return
  sshInstalling.value = true
  sshError.value = ''
  try {
    await apiRequest(`/api/devices/${createdDevice.value.id}/ssh/install`, {
      method: 'POST',
      body: JSON.stringify({ ...sshCredentials(), host_key_fingerprint: sshFingerprint.value, agent_token: tokenValue.value }),
    })
    closeSshDialog()
    closeToken()
    toast.add({ severity: 'success', summary: t('dev.ssh.success'), life: 8000 })
    await load()
  } catch (cause) {
    sshError.value = problem(cause, 'dev.ssh.error')
  } finally {
    sshInstalling.value = false
  }
}

// ----- add source -----
const sourceDialog = ref(false)
const sourceTarget = ref<DeviceRow | null>(null)
const sourceForm = reactive({ name: 'Syslog', type: 'syslog' })
const sourceTypes = computed(() => [
  { label: t('dev.source.syslog'), value: 'syslog' },
  { label: t('dev.source.windows'), value: 'windows_event' },
  { label: t('dev.source.journald'), value: 'linux_journald' },
  { label: t('dev.source.file'), value: 'file' },
  { label: t('dev.source.api'), value: 'api' },
  { label: t('dev.source.webhook'), value: 'webhook' },
])

function openSourceDialog(device: DeviceRow) {
  sourceTarget.value = device
  Object.assign(sourceForm, { name: 'Syslog', type: 'syslog' })
  fieldErrors.value = {}
  sourceDialog.value = true
}

async function submitSource() {
  if (!sourceTarget.value || saving.value) return
  saving.value = true
  fieldErrors.value = {}
  try {
    await apiRequest(`/api/devices/${sourceTarget.value.id}/sources`, {
      method: 'POST',
      body: JSON.stringify({ name: sourceForm.name.trim(), type: sourceForm.type, status: 'active' }),
    })
    sourceDialog.value = false
    toast.add({ severity: 'success', summary: t('dev.toast.sourceAdded', { name: sourceForm.name }), life: 3500 })
    const id = sourceTarget.value.id
    await load()
    if (drawerOpen.value && detail.value?.id === id) await openDetail(id)
  } catch (cause) {
    if (!applyErrors(cause)) fail(cause)
  } finally {
    saving.value = false
  }
}

// ----- device actions -----
async function approve(device: DeviceRow) {
  try {
    await apiRequest(`/api/devices/${device.id}`, { method: 'PATCH', body: JSON.stringify({ approved: true }) })
    toast.add({ severity: 'success', summary: t('dev.toast.approved', { name: device.name }), life: 4000 })
    await load()
    if (drawerOpen.value && detail.value?.id === device.id) await openDetail(device.id)
  } catch (cause) {
    fail(cause)
  }
}

async function setDisabled(device: DeviceRow, disabled: boolean) {
  try {
    await apiRequest(`/api/devices/${device.id}`, { method: 'PATCH', body: JSON.stringify({ disabled }) })
    toast.add({ severity: 'success', summary: t(disabled ? 'dev.toast.disabled' : 'dev.toast.enabled', { name: device.name }), life: 3000 })
    await load()
    if (drawerOpen.value && detail.value?.id === device.id) await openDetail(device.id)
  } catch (cause) {
    fail(cause)
  }
}

function askDisable(device: DeviceRow) {
  confirm.require({
    header: t('dev.confirm.disable.title', { name: device.name }),
    message: t('dev.confirm.disable.body'),
    icon: 'pi pi-pause-circle',
    rejectProps: { label: t('common.cancel'), severity: 'secondary', variant: 'text' },
    acceptProps: { label: t('dev.menu.disable') },
    accept: () => setDisabled(device, true),
  })
}

function askRotate(device: DeviceRow) {
  confirm.require({
    header: t('dev.confirm.rotate.title', { name: device.name }),
    message: t('dev.confirm.rotate.body'),
    icon: 'pi pi-key',
    rejectProps: { label: t('common.cancel'), severity: 'secondary', variant: 'text' },
    acceptProps: { label: t('dev.menu.rotate') },
    accept: async () => {
      try {
        const result = await apiRequest<{ agent_token: string }>(`/api/devices/${device.id}/token/rotate`, { method: 'POST' })
        showToken(result.agent_token, true)
      } catch (cause) {
        fail(cause)
      }
    },
  })
}

function askDelete(device: DeviceRow) {
  confirm.require({
    header: t('dev.confirm.delete.title', { name: device.name }),
    message: t('dev.confirm.delete.body'),
    icon: 'pi pi-trash',
    rejectProps: { label: t('common.cancel'), severity: 'secondary', variant: 'text' },
    acceptProps: { label: t('common.delete'), severity: 'danger' },
    accept: async () => {
      try {
        await apiRequest(`/api/devices/${device.id}`, { method: 'DELETE' })
        toast.add({ severity: 'success', summary: t('dev.toast.deleted', { name: device.name }), life: 3000 })
        if (detail.value?.id === device.id) drawerOpen.value = false
        await load()
      } catch (cause) {
        fail(cause)
      }
    },
  })
}

// ----- row menu -----
const menu = ref<InstanceType<typeof Menu> | null>(null)
const menuItems = ref<Record<string, unknown>[]>([])

function openMenu(event: Event, device: DeviceRow) {
  menuItems.value = [
    ...(device.status === 'unapproved' ? [{ label: t('dev.menu.approve'), icon: 'pi pi-check', command: () => approve(device) }] : []),
    { label: t('dev.menu.details'), icon: 'pi pi-info-circle', command: () => openDetail(device.id) },
    { label: t('dev.menu.addSource'), icon: 'pi pi-plus', command: () => openSourceDialog(device) },
    device.status === 'disabled'
      ? { label: t('dev.menu.enable'), icon: 'pi pi-play', command: () => setDisabled(device, false) }
      : { label: t('dev.menu.disable'), icon: 'pi pi-pause', command: () => askDisable(device) },
    ...(device.status === 'disabled' ? [] : [{ label: t('dev.menu.rotate'), icon: 'pi pi-key', command: () => askRotate(device) }]),
    { separator: true },
    { label: t('dev.menu.delete'), icon: 'pi pi-trash', class: 'menu-danger', command: () => askDelete(device) },
  ]
  menu.value?.toggle(event)
}

// ----- detail drawer -----
const drawerOpen = ref(false)
const detail = ref<DeviceRow | null>(null)

async function openDetail(id: number) {
  drawerOpen.value = true
  try {
    const result = await apiRequest<{ data: DeviceRow }>(`/api/devices/${id}`)
    detail.value = result.data
  } catch (cause) {
    drawerOpen.value = false
    fail(cause)
  }
}

async function setSourceStatus(source: SourceRow, status: 'active' | 'paused') {
  if (!detail.value) return
  try {
    await apiRequest(`/api/devices/${detail.value.id}/sources/${source.id}`, { method: 'PATCH', body: JSON.stringify({ status }) })
    await openDetail(detail.value.id)
  } catch (cause) {
    fail(cause)
  }
}

function askDeleteSource(source: SourceRow) {
  const device = detail.value
  if (!device) return
  confirm.require({
    header: t('common.delete'),
    message: source.name,
    icon: 'pi pi-trash',
    rejectProps: { label: t('common.cancel'), severity: 'secondary', variant: 'text' },
    acceptProps: { label: t('common.delete'), severity: 'danger' },
    accept: async () => {
      try {
        await apiRequest(`/api/devices/${device.id}/sources/${source.id}`, { method: 'DELETE' })
        toast.add({ severity: 'success', summary: t('dev.toast.sourceDeleted'), life: 3000 })
        await openDetail(device.id)
        await load()
      } catch (cause) {
        fail(cause)
      }
    },
  })
}

const sourceTypeLabel = (type: string) => sourceTypes.value.find((s) => s.value === type)?.label ?? type
const sourceIcon = (type: string) =>
  ({ syslog: 'pi-send', windows_event: 'pi-microsoft', linux_journald: 'pi-book', file: 'pi-file', api: 'pi-code', webhook: 'pi-link' })[type] ?? 'pi-database'

onMounted(load)
</script>

<template>
  <div class="space-y-5">
    <PageHeader :title="t('dev.title')" :subtitle="t('dev.subtitle')">
      <Button icon="pi pi-refresh" :aria-label="t('common.refresh')" severity="secondary" variant="outlined" :loading="loading" @click="load" />
      <Button :label="t('dev.add')" icon="pi pi-plus" @click="openDeviceDialog" />
    </PageHeader>

    <div v-if="pageError" role="alert" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-(--bad)/35 bg-(--bad)/10 px-4 py-3 text-sm text-(--bad)">
      <span>{{ pageError }}</span>
      <Button :label="t('common.retry')" size="small" severity="secondary" variant="text" @click="load" />
    </div>

    <div v-if="counts.unapproved > 0" role="status" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-(--beacon-amber)/50 bg-(--beacon-amber)/10 px-4 py-3 text-sm">
      <span class="font-medium">{{ t('dev.banner.unapproved', { count: counts.unapproved }) }}</span>
      <Button :label="t('dev.banner.review')" size="small" severity="secondary" variant="outlined" @click="statusFilter = 'unapproved'" />
    </div>

    <section class="panel overflow-hidden">
      <div class="flex flex-wrap items-center gap-3 border-b border-(--app-border) p-3">
        <IconField class="w-full sm:w-80">
          <InputIcon class="pi pi-search" />
          <InputText v-model="search" :placeholder="t('dev.search')" class="w-full" :aria-label="t('dev.search')" />
        </IconField>
        <div class="flex flex-wrap gap-1.5" role="group" :aria-label="t('dev.col.status')">
          <button
            v-for="key in statusFilters"
            :key="key"
            type="button"
            class="chip"
            :class="{ 'chip--on': statusFilter === key }"
            :aria-pressed="statusFilter === key"
            @click="statusFilter = key"
          >
            {{ key === 'all' ? t('dev.filter.all') : t(`status.${key}`) }}
            <span class="num text-(--app-muted)">{{ n(counts[key] ?? 0) }}</span>
          </button>
        </div>
      </div>

      <EmptyState
        v-if="!loading && !pageError && rows.length === 0"
        icon="pi-server"
        :title="t('dev.empty.title')"
        :body="t('dev.empty.body')"
      >
        <Button :label="t('dev.add')" icon="pi pi-plus" @click="openDeviceDialog" />
      </EmptyState>

      <DataTable
        v-else
        :value="filtered"
        :loading="loading"
        data-key="id"
        :paginator="filtered.length > 15"
        :rows="15"
        sort-field="name"
        :sort-order="1"
        row-hover
        scrollable
        table-style="min-width: 56rem"
        @row-click="(e) => openDetail((e.data as DeviceRow).id)"
      >
        <template #empty>
          <p class="py-8 text-center text-(--app-muted)">{{ t('dev.empty.filtered') }}</p>
        </template>
        <Column field="id" :header="t('dev.col.id')" sortable style="width: 5rem">
          <template #body="{ data }"><span class="mono ltr-text num text-[0.8125rem] text-(--app-muted)">{{ data.id }}</span></template>
        </Column>
        <Column field="name" :header="t('dev.col.name')" sortable>
          <template #body="{ data }">
            <div class="flex items-center gap-1.5 font-semibold">
              {{ data.name }}
              <i v-if="data.health_issues?.length" class="pi pi-exclamation-triangle text-xs text-(--sev-warning)" :title="t('dev.health.title')" :aria-label="t('dev.health.title')" />
            </div>
            <div class="text-xs text-(--app-muted)">{{ data.platform }}</div>
          </template>
        </Column>
        <Column field="hostname" :header="t('dev.col.host')">
          <template #body="{ data }">
            <div class="ltr-text mono text-[0.8125rem]">{{ data.hostname || '—' }}</div>
            <div class="ltr-text mono text-xs text-(--app-muted)">{{ data.ip_address || '—' }}</div>
          </template>
        </Column>
        <Column field="status" :header="t('dev.col.status')" sortable>
          <template #body="{ data }"><StatusTag :status="data.status" /></template>
        </Column>
        <Column field="last_seen_at" :header="t('dev.col.seen')" sortable>
          <template #body="{ data }"><span class="text-(--app-muted)">{{ data.last_seen_at ? ago(data.last_seen_at) : t('common.never') }}</span></template>
        </Column>
        <Column field="sources_count" :header="t('dev.col.sources')" sortable>
          <template #body="{ data }"><span class="num">{{ n(data.sources_count ?? 0) }}</span></template>
        </Column>
        <Column :header="t('dev.col.actions')" :exportable="false" style="width: 4rem">
          <template #body="{ data }">
            <Button
              icon="pi pi-ellipsis-v"
              severity="secondary"
              variant="text"
              rounded
              :aria-label="`${t('dev.menu')}: ${data.name}`"
              aria-haspopup="true"
              @click.stop="openMenu($event, data)"
            />
          </template>
        </Column>
      </DataTable>
    </section>

    <Menu ref="menu" :model="menuItems" popup />

    <!-- Add device -->
    <Dialog v-model:visible="deviceDialog" modal :header="t('dev.form.title')" :style="{ width: 'min(94vw, 32rem)' }">
      <form class="space-y-4" novalidate @submit.prevent="submitDevice">
        <div class="space-y-1.5">
          <label for="device-name" class="text-sm font-semibold">{{ t('dev.form.name') }}</label>
          <InputText id="device-name" v-model="form.name" class="w-full" required maxlength="150" :invalid="!!fieldErrors.name" autofocus />
          <p v-if="fieldErrors.name" class="text-xs text-(--bad)">{{ fieldErrors.name }}</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
          <div class="space-y-1.5">
            <label for="device-ip" class="text-sm font-semibold">{{ t('dev.form.ip') }}</label>
            <InputText id="device-ip" v-model="form.ip_address" class="mono w-full" dir="ltr" placeholder="10.10.0.1" :required="ipRequired" :invalid="!!fieldErrors.ip_address" autocomplete="off" />
            <p v-if="fieldErrors.ip_address" class="text-xs text-(--bad)">{{ fieldErrors.ip_address }}</p>
          </div>
          <div class="space-y-1.5">
            <label for="device-hostname" class="text-sm font-semibold">{{ t('dev.form.hostname') }}</label>
            <InputText id="device-hostname" v-model="form.hostname" class="mono w-full" dir="ltr" maxlength="255" :invalid="!!fieldErrors.hostname" />
            <p v-if="fieldErrors.hostname" class="text-xs text-(--bad)">{{ fieldErrors.hostname }}</p>
          </div>
        </div>
        <p class="-mt-2 text-xs leading-relaxed text-(--app-muted)">{{ t('dev.form.ipHelp') }}</p>
        <div class="space-y-1.5">
          <label for="device-platform" class="text-sm font-semibold">{{ t('dev.form.platform') }}</label>
          <InputText id="device-platform" v-model="form.platform" class="w-full" list="platforms" required maxlength="50" :invalid="!!fieldErrors.platform" />
          <datalist id="platforms"><option v-for="item in platformSuggestions" :key="item" :value="item" /></datalist>
          <p v-if="fieldErrors.platform" class="text-xs text-(--bad)">{{ fieldErrors.platform }}</p>
        </div>
        <div class="space-y-1.5">
          <label for="device-availability" class="text-sm font-semibold">{{ t('dev.form.availability') }}</label>
          <Select id="device-availability" v-model="form.availability_method" :options="availabilityOptions" option-label="label" option-value="value" class="w-full" />
          <p class="text-xs leading-relaxed text-(--app-muted)">{{ t('dev.form.availabilityHelp') }}</p>
        </div>
        <label class="flex cursor-pointer items-center gap-2.5 text-sm">
          <input v-model="form.createSyslog" type="checkbox" class="size-4 accent-(--p-primary-color)">
          {{ t('dev.form.syslog') }}
        </label>
        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" :label="t('common.cancel')" severity="secondary" variant="text" @click="deviceDialog = false" />
          <Button type="submit" :label="saving ? t('dev.form.saving') : t('dev.form.submit')" :loading="saving" :disabled="saving || !form.name.trim() || !form.platform.trim() || (ipRequired && !form.ip_address.trim())" />
        </div>
      </form>
    </Dialog>

    <!-- Add source -->
    <Dialog v-model:visible="sourceDialog" modal :header="t('dev.source.title', { device: sourceTarget?.name ?? '' })" :style="{ width: 'min(94vw, 30rem)' }">
      <form class="space-y-4" novalidate @submit.prevent="submitSource">
        <div class="space-y-1.5">
          <label for="source-name" class="text-sm font-semibold">{{ t('dev.source.name') }}</label>
          <InputText id="source-name" v-model="sourceForm.name" class="w-full" required maxlength="150" :invalid="!!fieldErrors.name" />
          <p v-if="fieldErrors.name" class="text-xs text-(--bad)">{{ fieldErrors.name }}</p>
        </div>
        <div class="space-y-1.5">
          <label for="source-type" class="text-sm font-semibold">{{ t('dev.source.type') }}</label>
          <Select id="source-type" v-model="sourceForm.type" :options="sourceTypes" option-label="label" option-value="value" class="w-full" />
          <p class="text-xs leading-relaxed text-(--app-muted)">{{ t('dev.source.note') }}</p>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" :label="t('common.cancel')" severity="secondary" variant="text" @click="sourceDialog = false" />
          <Button type="submit" :label="t('dev.source.submit')" :loading="saving" :disabled="saving || !sourceForm.name.trim()" />
        </div>
      </form>
    </Dialog>

    <!-- One-time token -->
    <Dialog v-model:visible="tokenDialog" modal :closable="false" :header="t('dev.token.title')" :style="{ width: 'min(94vw, 36rem)' }">
      <p class="mb-4 leading-7 text-(--app-muted)">{{ tokenRotated ? t('dev.token.rotated') : t('dev.token.help') }}</p>
      <div class="flex flex-col gap-2 sm:flex-row">
        <InputText :model-value="tokenValue" readonly class="mono w-full text-[0.8125rem]" dir="ltr" :aria-label="t('dev.token.title')" @focus="($event.target as HTMLInputElement).select()" />
        <Button
          :label="tokenCopied ? t('common.copied') : t('common.copy')"
          :icon="tokenCopied ? 'pi pi-check' : 'pi pi-copy'"
          severity="secondary"
          class="shrink-0"
          @click="copyToken"
        />
      </div>
      <div class="mt-6 flex flex-wrap justify-end gap-2">
        <Button v-if="createdDevice" :label="t('dev.ssh.install')" icon="pi pi-bolt" severity="secondary" variant="outlined" @click="openSshDialog" />
        <Button :label="t('dev.token.done')" @click="closeToken" />
      </div>
    </Dialog>

    <!-- Install agent over SSH -->
    <Dialog v-model:visible="sshDialog" modal :header="t('dev.ssh.title')" :style="{ width: 'min(94vw, 40rem)' }" @hide="closeSshDialog">
      <form class="space-y-4" novalidate @submit.prevent="testSsh">
        <p class="rounded-lg border border-(--app-border) bg-(--app-raised) px-3 py-2.5 text-sm leading-7 text-(--app-muted)">{{ t('dev.ssh.help') }}</p>
        <div class="grid gap-4 sm:grid-cols-[1fr_7rem]">
          <div class="space-y-1.5">
            <label for="ssh-host" class="text-sm font-semibold">{{ t('dev.ssh.host') }}</label>
            <InputText id="ssh-host" v-model="sshForm.host" class="mono w-full" dir="ltr" required autocomplete="off" />
          </div>
          <div class="space-y-1.5">
            <label for="ssh-port" class="text-sm font-semibold">{{ t('dev.ssh.port') }}</label>
            <InputText id="ssh-port" v-model="sshForm.port" class="mono w-full" dir="ltr" type="number" min="1" max="65535" required />
          </div>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
          <div class="space-y-1.5">
            <label for="ssh-username" class="text-sm font-semibold">{{ t('dev.ssh.username') }}</label>
            <InputText id="ssh-username" v-model="sshForm.username" class="mono w-full" dir="ltr" required autocomplete="off" />
          </div>
          <div class="space-y-1.5">
            <label for="ssh-auth" class="text-sm font-semibold">{{ t('dev.ssh.authType') }}</label>
            <Select id="ssh-auth" v-model="sshForm.auth_type" :options="sshAuthOptions" option-label="label" option-value="value" class="w-full" />
          </div>
        </div>
        <div v-if="sshForm.auth_type === 'password'" class="space-y-1.5">
          <label for="ssh-password" class="text-sm font-semibold">{{ t('dev.ssh.password') }}</label>
          <InputText id="ssh-password" v-model="sshForm.password" type="password" class="w-full" dir="ltr" required autocomplete="new-password" />
        </div>
        <template v-else>
          <div class="space-y-1.5">
            <label for="ssh-key" class="text-sm font-semibold">{{ t('dev.ssh.privateKey') }}</label>
            <Textarea id="ssh-key" v-model="sshForm.private_key" rows="6" class="mono w-full text-xs" dir="ltr" required autocomplete="off" spellcheck="false" />
          </div>
          <div class="space-y-1.5">
            <label for="ssh-passphrase" class="text-sm font-semibold">{{ t('dev.ssh.passphrase') }}</label>
            <InputText id="ssh-passphrase" v-model="sshForm.passphrase" type="password" class="w-full" dir="ltr" autocomplete="new-password" />
          </div>
        </template>

        <div v-if="sshFingerprint" class="space-y-2.5 rounded-lg border border-(--beacon-amber)/50 bg-(--beacon-amber)/10 p-3.5">
          <p class="text-sm font-semibold">{{ t('dev.ssh.verifyHost') }}</p>
          <code class="mono ltr-text block break-all text-xs">{{ sshFingerprint }}</code>
          <label class="flex cursor-pointer items-start gap-2.5 text-sm">
            <input v-model="sshTrusted" type="checkbox" class="mt-1.5 size-4 accent-(--p-primary-color)">
            <span>{{ t('dev.ssh.trustHost') }}</span>
          </label>
        </div>

        <p v-if="sshError" role="alert" class="rounded-lg border border-(--bad)/35 bg-(--bad)/10 px-3 py-2 text-sm text-(--bad)">{{ sshError }}</p>

        <div class="flex flex-wrap justify-end gap-2 pt-2">
          <Button type="button" :label="t('common.cancel')" severity="secondary" variant="text" @click="closeSshDialog" />
          <Button v-if="!sshFingerprint" type="submit" :label="sshTesting ? t('dev.ssh.testing') : t('dev.ssh.test')" :loading="sshTesting" :disabled="sshTesting" />
          <Button
            v-else
            type="button"
            icon="pi pi-download"
            :label="sshInstalling ? t('dev.ssh.installing') : t('dev.ssh.install')"
            :loading="sshInstalling"
            :disabled="sshInstalling || !sshTrusted"
            @click="installOverSsh"
          />
        </div>
      </form>
    </Dialog>

    <!-- Device detail -->
    <Drawer v-model:visible="drawerOpen" :position="dir === 'rtl' ? 'left' : 'right'" :header="detail?.name ?? ''" :style="{ width: 'min(100vw, 34rem)' }">
      <div v-if="detail" class="space-y-7">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <StatusTag :status="detail.status" />
          <div class="flex gap-1.5">
            <Button :label="t('dev.menu.addSource')" icon="pi pi-plus" size="small" severity="secondary" variant="outlined" @click="openSourceDialog(detail)" />
          </div>
        </div>

        <dl class="grid grid-cols-2 gap-x-6 gap-y-4">
          <div class="min-w-0">
            <dt class="text-xs text-(--app-muted)">{{ t('dev.detail.hostname') }}</dt>
            <dd class="mono ltr-text truncate text-[0.8125rem]">{{ detail.hostname || '—' }}</dd>
          </div>
          <div class="min-w-0">
            <dt class="text-xs text-(--app-muted)">{{ t('dev.detail.ip') }}</dt>
            <dd class="mono ltr-text text-[0.8125rem]">{{ detail.ip_address || '—' }}</dd>
          </div>
          <div class="min-w-0">
            <dt class="text-xs text-(--app-muted)">{{ t('dev.detail.platform') }}</dt>
            <dd class="font-medium">{{ detail.platform }}</dd>
          </div>
          <div class="min-w-0">
            <dt class="text-xs text-(--app-muted)">{{ t('dev.detail.agent') }}</dt>
            <dd class="mono ltr-text text-[0.8125rem]">{{ detail.agent_version || '—' }}</dd>
          </div>
          <div class="min-w-0">
            <dt class="text-xs text-(--app-muted)">{{ t('dev.detail.seen') }}</dt>
            <dd>{{ detail.last_seen_at ? ago(detail.last_seen_at) : t('common.never') }}</dd>
          </div>
          <div v-if="detail.availability_method" class="min-w-0">
            <dt class="text-xs text-(--app-muted)">{{ t('dev.form.availability') }}</dt>
            <dd class="font-medium">{{ detail.availability_method === 'icmp' ? t('dev.form.icmpCheck') : t('dev.form.agentCheck') }}</dd>
          </div>
          <div class="min-w-0">
            <dt class="text-xs text-(--app-muted)">{{ t('dev.detail.uuid') }}</dt>
            <dd class="mono ltr-text truncate text-xs" :title="detail.uuid">{{ detail.uuid }}</dd>
          </div>
        </dl>

        <section v-if="detail.availability_method !== 'icmp'">
          <h3 class="mb-2 font-bold">{{ t('dev.health.title') }}</h3>
          <p v-if="!detail.agent_health" class="text-(--app-muted)">{{ t('dev.health.none') }}</p>
          <template v-else>
            <ul v-if="detail.health_issues?.length" class="flex flex-col gap-2">
              <li v-for="issue in detail.health_issues" :key="issue" class="flex items-start gap-2 rounded-lg border border-(--sev-warning)/35 bg-(--sev-warning)/10 px-3 py-2 text-sm">
                <i class="pi pi-exclamation-triangle mt-0.5 text-(--sev-warning)" aria-hidden="true" />
                <span>{{ t(`dev.health.issue.${issue}` as MessageKey) }}</span>
              </li>
            </ul>
            <p v-else class="flex items-center gap-2"><i class="pi pi-check-circle text-(--ok)" aria-hidden="true" />{{ t('dev.health.ok') }}</p>
            <dl class="mt-3 grid grid-cols-2 gap-x-6 gap-y-3 text-sm">
              <div v-if="detail.agent_health.channels_active !== undefined">
                <dt class="text-xs text-(--app-muted)">{{ t('dev.health.channels') }}</dt>
                <dd class="num">{{ n(Number(detail.agent_health.channels_active)) }}</dd>
              </div>
              <div v-if="detail.agent_health.spool_bytes !== undefined">
                <dt class="text-xs text-(--app-muted)">{{ t('dev.health.spool') }}</dt>
                <dd class="num">{{ n(Math.round(Number(detail.agent_health.spool_bytes) / 1024)) }} KB</dd>
              </div>
            </dl>
            <p v-if="detail.agent_health_at" class="mt-2 text-xs text-(--app-muted)">{{ t('dev.health.reported', { when: ago(detail.agent_health_at) }) }}</p>
          </template>
        </section>

        <section>
          <h3 class="mb-2 font-bold">{{ t('dev.detail.sources') }}</h3>
          <p v-if="!detail.sources?.length" class="rounded-lg border border-dashed border-(--app-border) px-4 py-6 text-center text-(--app-muted)">
            {{ t('dev.detail.noSources') }}
          </p>
          <ul v-else class="hairlines rounded-lg border border-(--app-border)">
            <li v-for="source in detail.sources" :key="source.id" class="flex items-center gap-3 px-4 py-3">
              <i class="pi text-(--app-muted)" :class="sourceIcon(source.type)" aria-hidden="true" />
              <div class="min-w-0 flex-1">
                <p class="truncate font-semibold">{{ source.name }}</p>
                <p class="text-xs text-(--app-muted)">
                  {{ sourceTypeLabel(source.type) }}
                  —
                  {{ source.last_event_at ? t('dev.source.lastEvent', { when: ago(source.last_event_at) }) : t('dev.source.noEvent') }}
                </p>
              </div>
              <span class="text-xs font-semibold" :class="source.status === 'active' ? 'text-(--ok)' : 'text-(--app-muted)'">
                {{ source.status === 'active' ? t('dev.source.active') : t('dev.source.paused') }}
              </span>
              <Button
                :icon="source.status === 'active' ? 'pi pi-pause' : 'pi pi-play'"
                severity="secondary"
                variant="text"
                rounded
                size="small"
                :aria-label="source.status === 'active' ? t('dev.source.pause') : t('dev.source.resume')"
                @click="setSourceStatus(source, source.status === 'active' ? 'paused' : 'active')"
              />
              <Button icon="pi pi-trash" severity="danger" variant="text" rounded size="small" :aria-label="t('common.delete')" @click="askDeleteSource(source)" />
            </li>
          </ul>
        </section>
      </div>
    </Drawer>
  </div>
</template>

<style scoped>
.chip {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.3rem 0.75rem;
  border: 1px solid var(--app-border);
  border-radius: 999px;
  font-size: 0.8125rem;
  font-weight: 500;
  color: var(--p-text-muted-color);
  transition: background-color 0.15s, border-color 0.15s, color 0.15s;
}
.chip:hover { background: var(--app-raised); }
.chip--on {
  border-color: var(--p-primary-color);
  background: var(--p-highlight-background);
  color: var(--p-highlight-color);
  font-weight: 700;
}
:global(.menu-danger .p-menu-item-label),
:global(.menu-danger .p-menu-item-icon) { color: var(--bad); }
</style>
