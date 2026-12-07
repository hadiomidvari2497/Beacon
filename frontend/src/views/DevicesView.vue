<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { FilterMatchMode } from '@primevue/core/api'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import StatusTag from '@/components/StatusTag.vue'
import { apiRequest } from '@/composables/useAuth'
import { useLocale } from '@/composables/useLocale'

type DeviceStatus = 'online' | 'offline' | 'pending' | 'disabled'
interface DeviceRow {
  id: number
  name: string
  hostname: string | null
  ip_address: string | null
  platform: string
  availability_method: 'agent' | 'icmp'
  status: DeviceStatus
  last_seen_at: string | null
  agent_version: string | null
  sources_count: number
}
interface SourceTypeOption { label: string; value: string }

const { t, n, ago } = useLocale()
const rows = ref<DeviceRow[]>([])
const loading = ref(false)
const savingDevice = ref(false)
const savingSource = ref(false)
const pageError = ref('')
const notice = ref('')
const filters = ref({ global: { value: null as string | null, matchMode: FilterMatchMode.CONTAINS } })
const deviceDialog = ref(false)
const tokenDialog = ref(false)
const sourceDialog = ref(false)
const agentToken = ref('')
const copied = ref(false)
const createdDeviceId = ref<number | null>(null)
const createdDeviceHost = ref('')
const sshInstallDialog = ref(false)
const testingSsh = ref(false)
const installingSsh = ref(false)
const sshFingerprint = ref('')
const sshError = ref('')
const trustHostKey = ref(false)
const sshForm = reactive({ host: '', port: '22', username: 'root', auth_type: 'password' as 'password' | 'private_key', password: '', private_key: '', passphrase: '' })
const selectedDevice = ref<DeviceRow | null>(null)
const deviceForm = reactive({ name: '', hostname: '', ip_address: '', platform: 'linux', availability_method: 'agent' as 'agent' | 'icmp', createSyslog: true })
const sourceForm = reactive({ name: 'Syslog', type: 'syslog' })
const sourceTypes: SourceTypeOption[] = [
  { label: t('dev.source.syslog'), value: 'syslog' },
  { label: t('dev.source.windows'), value: 'windows_event' },
  { label: t('dev.source.journald'), value: 'linux_journald' },
  { label: t('dev.source.file'), value: 'file' },
  { label: t('dev.source.api'), value: 'api' },
  { label: t('dev.source.webhook'), value: 'webhook' },
]

async function loadDevices() {
  loading.value = true
  pageError.value = ''
  try {
    const response = await apiRequest<{ data: { data: DeviceRow[] } }>('/api/devices')
    rows.value = response.data.data
  } catch (error) {
    const message = error instanceof Error ? error.message : ''
    pageError.value = message.includes('(403)') ? t('dev.error.permission') : (message || t('dev.loadError'))
  } finally {
    loading.value = false
  }
}

function openDeviceDialog() {
  Object.assign(deviceForm, { name: '', hostname: '', ip_address: '', platform: 'linux', availability_method: 'agent', createSyslog: true })
  pageError.value = ''
  deviceDialog.value = true
}

async function submitDevice() {
  if (savingDevice.value) return
  savingDevice.value = true
  pageError.value = ''
  try {
    const result = await apiRequest<{ data: DeviceRow; agent_token: string }>('/api/devices', {
      method: 'POST',
      body: JSON.stringify({
        name: deviceForm.name,
        hostname: deviceForm.hostname || null,
        ip_address: deviceForm.ip_address || null,
        platform: deviceForm.platform,
        availability_method: deviceForm.availability_method,
      }),
    })
    agentToken.value = result.agent_token
    createdDeviceId.value = result.data.id
    createdDeviceHost.value = deviceForm.ip_address || deviceForm.hostname || ''
    if (deviceForm.createSyslog) {
      try {
        await apiRequest('/api/devices/' + result.data.id + '/sources', {
          method: 'POST',
          body: JSON.stringify({ name: 'Syslog', type: 'syslog', status: 'active' }),
        })
      } catch {
        notice.value = t('dev.form.sourceWarning')
      }
    }
    deviceDialog.value = false
    tokenDialog.value = true
    await loadDevices()
  } catch (error) {
    pageError.value = error instanceof Error ? error.message : t('dev.loadError')
  } finally {
    savingDevice.value = false
  }
}

function openSourceDialog(device: DeviceRow) {
  selectedDevice.value = device
  Object.assign(sourceForm, { name: 'Syslog', type: 'syslog' })
  notice.value = ''
  sourceDialog.value = true
}

async function submitSource() {
  if (!selectedDevice.value || savingSource.value) return
  savingSource.value = true
  pageError.value = ''
  try {
    await apiRequest('/api/devices/' + selectedDevice.value.id + '/sources', {
      method: 'POST',
      body: JSON.stringify({ name: sourceForm.name, type: sourceForm.type, status: 'active' }),
    })
    sourceDialog.value = false
    notice.value = t('dev.source.created')
    await loadDevices()
  } catch (error) {
    pageError.value = error instanceof Error ? error.message : t('dev.source.error')
  } finally {
    savingSource.value = false
  }
}

async function copyToken() {
  try {
    await navigator.clipboard.writeText(agentToken.value)
    copied.value = true
  } catch {
    pageError.value = 'Clipboard access is unavailable. Select and copy the token manually.'
  }
}
function openSshInstallDialog() {
  if (!createdDeviceId.value) return
  Object.assign(sshForm, {
    host: createdDeviceHost.value,
    port: '22',
    username: 'root',
    auth_type: 'password',
    password: '',
    private_key: '',
    passphrase: '',
  })
  sshFingerprint.value = ''
  sshError.value = ''
  trustHostKey.value = false
  sshInstallDialog.value = true
}

function closeSshInstallDialog() {
  sshInstallDialog.value = false
  Object.assign(sshForm, { password: '', private_key: '', passphrase: '' })
  sshFingerprint.value = ''
  trustHostKey.value = false
}

function sshCredentials() {
  return {
    host: sshForm.host,
    port: sshForm.port,
    username: sshForm.username,
    auth_type: sshForm.auth_type,
    password: sshForm.auth_type === 'password' ? sshForm.password : undefined,
    private_key: sshForm.auth_type === 'private_key' ? sshForm.private_key : undefined,
    passphrase: sshForm.auth_type === 'private_key' ? (sshForm.passphrase || undefined) : undefined,
  }
}

async function testSshConnection() {
  if (!createdDeviceId.value || testingSsh.value) return
  testingSsh.value = true
  sshError.value = ''
  sshFingerprint.value = ''
  trustHostKey.value = false
  try {
    const result = await apiRequest<{ status: string; host_key_fingerprint: string }>(
      '/api/devices/' + createdDeviceId.value + '/ssh/test',
      { method: 'POST', body: JSON.stringify(sshCredentials()) },
    )
    sshFingerprint.value = result.host_key_fingerprint
  } catch (error) {
    sshError.value = error instanceof Error ? error.message : t('dev.ssh.error')
  } finally {
    testingSsh.value = false
  }
}

async function installAgentOverSsh() {
  if (!createdDeviceId.value || !sshFingerprint.value || !trustHostKey.value || installingSsh.value) return
  installingSsh.value = true
  sshError.value = ''
  try {
    await apiRequest('/api/devices/' + createdDeviceId.value + '/ssh/install', {
      method: 'POST',
      body: JSON.stringify({
        ...sshCredentials(),
        host_key_fingerprint: sshFingerprint.value,
        agent_token: agentToken.value,
      }),
    })
    closeSshInstallDialog()
    tokenDialog.value = false
    notice.value = t('dev.ssh.success')
    agentToken.value = ''
    createdDeviceId.value = null
    createdDeviceHost.value = ''
    await loadDevices()
  } catch (error) {
    sshError.value = error instanceof Error ? error.message : t('dev.ssh.error')
  } finally {
    installingSsh.value = false
  }
}

function closeTokenDialog() {
  tokenDialog.value = false
  agentToken.value = ''
  createdDeviceId.value = null
  createdDeviceHost.value = ''
  copied.value = false
}

onMounted(loadDevices)
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h2 class="text-2xl font-bold">{{ t('dev.title') }}</h2>
        <p class="mt-1 text-(--app-muted)">{{ t('dev.subtitle') }}</p>
      </div>
      <Button :label="t('dev.add')" icon="pi pi-plus" @click="openDeviceDialog" />
    </div>

    <div v-if="notice" class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm" role="status">
      {{ notice }}
      <button class="ms-3 underline" type="button" @click="notice = ''">{{ t('dev.form.close') }}</button>
    </div>
    <div v-if="pageError" class="rounded-lg border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-600 dark:text-red-300" role="alert">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <span>{{ pageError }}</span>
        <Button :label="t('dev.retry')" icon="pi pi-refresh" severity="secondary" text size="small" @click="loadDevices" />
      </div>
    </div>

    <section class="panel overflow-hidden">
      <div class="p-4">
        <IconField class="w-full sm:w-80">
          <InputIcon class="pi pi-search" />
          <InputText v-model="filters.global.value" :placeholder="t('dev.search')" class="w-full" />
        </IconField>
      </div>
      <DataTable
        v-model:filters="filters"
        :value="rows"
        :loading="loading"
        :global-filter-fields="['name', 'hostname', 'ip_address', 'platform']"
        data-key="id"
        paginator
        :rows="10"
        sort-field="name"
        :sort-order="1"
        row-hover
        scrollable
        table-style="min-width: 58rem"
      >
        <template #empty>{{ loading ? t('dev.loading') : t('dev.empty') }}</template>
        <Column field="id" :header="t('dev.col.id')" sortable>
          <template #body="{ data }"><span class="mono ltr-text tabular-nums">{{ data.id }}</span></template>
        </Column>
        <Column field="name" :header="t('dev.col.name')" sortable />
        <Column field="hostname" :header="t('dev.col.host')" sortable>
          <template #body="{ data }">
            <div class="ltr-text">
              <div class="mono">{{ data.hostname || '—' }}</div>
              <div class="mono text-xs text-(--app-muted)">{{ data.ip_address || '—' }}</div>
            </div>
          </template>
        </Column>
        <Column field="platform" :header="t('dev.col.platform')" sortable />
        <Column field="status" :header="t('dev.col.status')" sortable>
          <template #body="{ data }"><StatusTag :status="data.status" /></template>
        </Column>
        <Column field="last_seen_at" :header="t('dev.col.seen')" sortable>
          <template #body="{ data }"><span class="text-(--app-muted)">{{ ago(data.last_seen_at) }}</span></template>
        </Column>
        <Column field="agent_version" :header="t('dev.col.agent')">
          <template #body="{ data }"><span class="mono ltr-text">{{ data.agent_version || '—' }}</span></template>
        </Column>
        <Column field="sources_count" :header="t('dev.col.sources')" sortable>
          <template #body="{ data }"><span class="tabular-nums">{{ n(data.sources_count) }}</span></template>
        </Column>
        <Column :header="t('dev.addSource')" :exportable="false">
          <template #body="{ data }">
            <Button icon="pi pi-plus" :label="t('dev.addSource')" severity="secondary" text size="small" @click="openSourceDialog(data)" />
          </template>
        </Column>
      </DataTable>
    </section>

    <Dialog v-model:visible="deviceDialog" modal :header="t('dev.form.title')" :style="{ width: 'min(94vw, 34rem)' }">
      <form class="space-y-4" @submit.prevent="submitDevice">
        <div class="space-y-1">
          <label for="device-name" class="text-sm font-medium">{{ t('dev.form.name') }}</label>
          <InputText id="device-name" v-model="deviceForm.name" class="w-full" required maxlength="150" />
        </div>
        <div class="space-y-1">
          <label for="device-hostname" class="text-sm font-medium">{{ t('dev.form.hostname') }}</label>
          <InputText id="device-hostname" v-model="deviceForm.hostname" class="w-full" maxlength="255" />
        </div>
        <div class="space-y-1">
          <label for="device-ip" class="text-sm font-medium">{{ t('dev.form.ip') }}</label>
          <InputText id="device-ip" v-model="deviceForm.ip_address" class="w-full" placeholder="192.0.2.10" :required="deviceForm.createSyslog || deviceForm.availability_method === 'icmp'" autocomplete="off" />
          <p class="text-xs text-(--app-muted)">{{ t('dev.form.ipHelp') }}</p>
        </div>
        <div class="space-y-1">
          <label for="device-platform" class="text-sm font-medium">{{ t('dev.form.platform') }}</label>
          <InputText id="device-platform" v-model="deviceForm.platform" class="w-full" required maxlength="50" />
        </div>
        <div class="space-y-1">
          <label for="device-availability" class="text-sm font-medium">{{ t('dev.form.availability') }}</label>
          <select id="device-availability" v-model="deviceForm.availability_method" class="w-full rounded-lg border border-(--app-border) bg-(--app-card) px-3 py-2 text-sm">
            <option value="agent">{{ t('dev.form.agentCheck') }}</option>
            <option value="icmp">{{ t('dev.form.icmpCheck') }}</option>
          </select>
          <p class="text-xs text-(--app-muted)">{{ t('dev.form.availabilityHelp') }}</p>
        </div>
        <label class="flex items-start gap-2 text-sm">
          <input v-model="deviceForm.createSyslog" type="checkbox" class="mt-1 accent-(--p-primary-color)" />
          <span>{{ t('dev.form.syslog') }}</span>
        </label>
        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" :label="t('dev.form.cancel')" severity="secondary" text @click="deviceDialog = false" />
          <Button type="submit" :label="savingDevice ? t('dev.form.saving') : t('dev.form.submit')" icon="pi pi-check" :loading="savingDevice" :disabled="savingDevice" />
        </div>
      </form>
    </Dialog>

    <Dialog v-model:visible="sourceDialog" modal :header="t('dev.source.title')" :style="{ width: 'min(94vw, 32rem)' }">
      <form class="space-y-4" @submit.prevent="submitSource">
        <div class="space-y-1">
          <label for="source-name" class="text-sm font-medium">{{ t('dev.source.name') }}</label>
          <InputText id="source-name" v-model="sourceForm.name" class="w-full" required maxlength="150" />
        </div>
        <div class="space-y-1">
          <label for="source-type" class="text-sm font-medium">{{ t('dev.source.type') }}</label>
          <Select id="source-type" v-model="sourceForm.type" :options="sourceTypes" option-label="label" option-value="value" class="w-full" />
          <p class="text-xs text-(--app-muted)">{{ t('dev.source.collectorNote') }}</p>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" :label="t('dev.form.cancel')" severity="secondary" text @click="sourceDialog = false" />
          <Button type="submit" :label="savingSource ? t('dev.form.saving') : t('dev.source.submit')" icon="pi pi-check" :loading="savingSource" :disabled="savingSource" />
        </div>
      </form>
    </Dialog>

    <Dialog v-model:visible="sshInstallDialog" modal :header="t('dev.ssh.title')" :style="{ width: 'min(94vw, 42rem)' }">
      <form class="space-y-4" @submit.prevent="testSshConnection">
        <p class="text-sm text-(--app-muted)">{{ t('dev.ssh.help') }}</p>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div class="space-y-1">
            <label for="ssh-host" class="text-sm font-medium">{{ t('dev.ssh.host') }}</label>
            <InputText id="ssh-host" v-model="sshForm.host" class="w-full" required autocomplete="off" />
          </div>
          <div class="space-y-1">
            <label for="ssh-port" class="text-sm font-medium">{{ t('dev.ssh.port') }}</label>
            <InputText id="ssh-port" v-model="sshForm.port" type="number" min="1" max="65535" class="w-full" required />
          </div>
          <div class="space-y-1">
            <label for="ssh-username" class="text-sm font-medium">{{ t('dev.ssh.username') }}</label>
            <InputText id="ssh-username" v-model="sshForm.username" class="w-full" required autocomplete="off" />
          </div>
          <div class="space-y-1">
            <label for="ssh-auth" class="text-sm font-medium">{{ t('dev.ssh.authType') }}</label>
            <select id="ssh-auth" v-model="sshForm.auth_type" class="w-full rounded-lg border border-(--app-border) bg-(--app-card) px-3 py-2 text-sm">
              <option value="password">{{ t('dev.ssh.password') }}</option>
              <option value="private_key">{{ t('dev.ssh.privateKey') }}</option>
            </select>
          </div>
        </div>
        <div v-if="sshForm.auth_type === 'password'" class="space-y-1">
          <label for="ssh-password" class="text-sm font-medium">{{ t('dev.ssh.password') }}</label>
          <InputText id="ssh-password" v-model="sshForm.password" type="password" class="w-full" required autocomplete="new-password" />
        </div>
        <template v-else>
          <div class="space-y-1">
            <label for="ssh-private-key" class="text-sm font-medium">{{ t('dev.ssh.privateKey') }}</label>
            <textarea id="ssh-private-key" v-model="sshForm.private_key" rows="6" class="w-full rounded-lg border border-(--app-border) bg-(--app-card) px-3 py-2 font-mono text-xs" required autocomplete="off" />
          </div>
          <div class="space-y-1">
            <label for="ssh-passphrase" class="text-sm font-medium">{{ t('dev.ssh.passphrase') }}</label>
            <InputText id="ssh-passphrase" v-model="sshForm.passphrase" type="password" class="w-full" autocomplete="new-password" />
          </div>
        </template>
        <div v-if="sshFingerprint" class="rounded-lg border border-(--app-border) p-3 space-y-2">
          <p class="text-sm font-medium">{{ t('dev.ssh.verifyHost') }}</p>
          <code class="block break-all text-xs">{{ sshFingerprint }}</code>
          <label class="flex items-start gap-2 text-sm">
            <input v-model="trustHostKey" type="checkbox" class="mt-1 accent-(--p-primary-color)" />
            <span>{{ t('dev.ssh.trustHost') }}</span>
          </label>
        </div>
        <p v-if="sshError" class="text-sm text-red-600 dark:text-red-300" role="alert">{{ sshError }}</p>
        <div class="flex flex-wrap justify-end gap-2 pt-2">
          <Button type="button" :label="t('dev.form.cancel')" severity="secondary" text @click="closeSshInstallDialog" />
          <Button v-if="!sshFingerprint" type="submit" :label="testingSsh ? t('dev.ssh.testing') : t('dev.ssh.test')" :loading="testingSsh" :disabled="testingSsh" />
          <Button v-else type="button" :label="installingSsh ? t('dev.ssh.installing') : t('dev.ssh.install')" icon="pi pi-download" :loading="installingSsh" :disabled="installingSsh || !trustHostKey" @click="installAgentOverSsh" />
        </div>
      </form>
    </Dialog>

    <Dialog v-model:visible="tokenDialog" modal :header="t('dev.form.tokenTitle')" :closable="false" :style="{ width: 'min(94vw, 38rem)' }">
      <p class="mb-3 text-sm text-(--app-muted)">{{ t('dev.form.tokenHelp') }}</p>
      <div class="flex flex-col gap-2 sm:flex-row">
        <InputText :model-value="agentToken" readonly class="w-full font-mono" />
        <Button :label="copied ? t('dev.form.copied') : t('dev.form.copy')" icon="pi pi-copy" severity="secondary" @click="copyToken" />
      </div>
      <div class="mt-5 flex flex-wrap justify-end gap-2">
        <Button :label="t('dev.ssh.install')" icon="pi pi-bolt" severity="success" @click="openSshInstallDialog" />
        <Button :label="t('dev.form.close')" severity="secondary" @click="closeTokenDialog" />
      </div>
    </Dialog>
  </div>
</template>
