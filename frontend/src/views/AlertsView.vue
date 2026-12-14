<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import Button from 'primevue/button'
import Checkbox from 'primevue/checkbox'
import Dialog from 'primevue/dialog'
import InputNumber from 'primevue/inputnumber'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import SelectButton from 'primevue/selectbutton'
import ToggleSwitch from 'primevue/toggleswitch'
import { useConfirm } from 'primevue/useconfirm'
import { useToast } from 'primevue/usetoast'
import EmptyState from '@/components/EmptyState.vue'
import PageHeader from '@/components/PageHeader.vue'
import { ApiError, apiRequest, hasRole } from '@/composables/useAuth'
import { formatDateTime } from '@/composables/useFormat'
import { useLocale } from '@/composables/useLocale'
import type { MessageKey } from '@/i18n/messages'
import type { AlertRow, AlertRuleRow, AlertSeverity, ChannelRow } from '@/types'

const { t, n } = useLocale()
const toast = useToast()
const confirm = useConfirm()

type Tab = 'history' | 'rules' | 'channels'
const canRules = hasRole('admin', 'operator')
const canChannels = hasRole('admin')
const tab = ref<Tab>('history')
const tabOptions = computed(() => {
  const options = [{ label: t('alerts.tab.history'), value: 'history' as Tab }]
  if (canRules) options.push({ label: t('alerts.tab.rules'), value: 'rules' as Tab })
  if (canChannels) options.push({ label: t('alerts.tab.channels'), value: 'channels' as Tab })
  return options
})

const ACTIVITIES = ['logon_failed', 'logon_ok', 'logoff', 'link_down', 'link_up', 'config_change', 'neighbor_change', 'acl_denied', 'fw_drop', 'sip_auth_failed', 'sip_registered', 'sip_unreachable', 'radius_reject', 'radius_accept'] as const

const alerts = ref<AlertRow[]>([])
const openCount = ref(0)
const rules = ref<AlertRuleRow[]>([])
const channels = ref<ChannelRow[]>([])
const loading = ref(true)
const pageError = ref('')

function problem(cause: unknown, fallback: MessageKey): string {
  if (cause instanceof ApiError && cause.status === 403) return t('alerts.error.permission')
  return cause instanceof Error && cause.message ? cause.message : t(fallback)
}

function fail(cause: unknown) {
  toast.add({ severity: 'error', summary: t('common.error'), detail: problem(cause, 'alerts.loadError'), life: 6000 })
}

async function load() {
  loading.value = true
  pageError.value = ''
  try {
    const history = await apiRequest<{ data: AlertRow[]; meta: { open: number } }>('/api/alerts?per_page=100')
    alerts.value = history.data
    openCount.value = history.meta.open
    if (canRules) rules.value = (await apiRequest<{ data: AlertRuleRow[] }>('/api/alert-rules')).data
    if (canChannels) channels.value = (await apiRequest<{ data: ChannelRow[] }>('/api/notification-channels')).data
  } catch (cause) {
    pageError.value = problem(cause, 'alerts.loadError')
  } finally {
    loading.value = false
  }
}
onMounted(load)

const severityColor: Record<AlertSeverity, string> = { critical: 'var(--sev-critical)', warning: 'var(--sev-warning)', info: 'var(--sev-notice)' }

// ---------------- rules ----------------
interface RuleForm {
  id: number | null
  name: string
  type: 'event_threshold' | 'device_offline'
  enabled: boolean
  severity: AlertSeverity
  activity: string
  severity_max: number
  q: string
  group_by: string
  threshold: number
  window: number
  cooldown: number
  channel_ids: number[]
}

const blankRule = (): RuleForm => ({
  id: null, name: '', type: 'event_threshold', enabled: true, severity: 'warning', activity: 'any',
  severity_max: -1, q: '', group_by: 'none', threshold: 5, window: 5, cooldown: 30, channel_ids: [],
})

const TEMPLATES: Record<string, { key: MessageKey; values: Partial<RuleForm> }> = {
  bruteforce: { key: 'alerts.tpl.bruteforce', values: { type: 'event_threshold', severity: 'critical', activity: 'logon_failed', group_by: 'peer_ip', threshold: 10, window: 5, cooldown: 30 } },
  sip: { key: 'alerts.tpl.sip', values: { type: 'event_threshold', severity: 'critical', activity: 'sip_auth_failed', group_by: 'peer_ip', threshold: 20, window: 10, cooldown: 30 } },
  flap: { key: 'alerts.tpl.flap', values: { type: 'event_threshold', severity: 'warning', activity: 'link_down', group_by: 'actor', threshold: 5, window: 10, cooldown: 30 } },
  config: { key: 'alerts.tpl.config', values: { type: 'event_threshold', severity: 'info', activity: 'config_change', group_by: 'none', threshold: 1, window: 1, cooldown: 1 } },
  offline: { key: 'alerts.tpl.offline', values: { type: 'device_offline', severity: 'critical', threshold: 5 } },
}

const ruleDialog = ref(false)
const ruleForm = reactive<RuleForm>(blankRule())
const ruleErrors = ref<Record<string, string>>({})
const saving = ref(false)
const template = ref('none')

const templateOptions = computed(() => [
  { label: t('alerts.tpl.none'), value: 'none' },
  ...Object.entries(TEMPLATES).map(([value, item]) => ({ label: t(item.key), value })),
])
const typeOptions = computed(() => [
  { label: t('alerts.rule.type.event_threshold'), value: 'event_threshold' },
  { label: t('alerts.rule.type.device_offline'), value: 'device_offline' },
])
const severityOptions = computed(() => (['info', 'warning', 'critical'] as const).map((value) => ({ label: t(`alerts.sev.${value}` as MessageKey), value })))
const activityOptions = computed(() => [
  { label: t('alerts.rule.activityAny'), value: 'any' },
  ...ACTIVITIES.map((value) => ({ label: t(`ev.activity.${value}` as MessageKey), value })),
])
const sevmaxOptions = computed(() => [
  { label: t('alerts.rule.sevmaxAny'), value: -1 },
  { label: t('alerts.rule.sevmax3'), value: 3 },
  { label: t('alerts.rule.sevmax4'), value: 4 },
])
const groupOptions = computed(() => [
  { label: t('alerts.rule.groupNone'), value: 'none' },
  { label: t('alerts.rule.group.peer_ip'), value: 'peer_ip' },
  { label: t('alerts.rule.group.actor'), value: 'actor' },
  { label: t('alerts.rule.group.hostname'), value: 'hostname' },
])

function applyErrors(cause: unknown): boolean {
  if (cause instanceof ApiError && cause.status === 422 && cause.errors) {
    ruleErrors.value = Object.fromEntries(Object.entries(cause.errors).map(([field, messages]) => [field, messages[0] ?? '']))
    return true
  }
  return false
}

function openRule(rule?: AlertRuleRow) {
  ruleErrors.value = {}
  template.value = 'none'
  if (!rule) {
    Object.assign(ruleForm, blankRule())
  } else {
    const c = rule.conditions ?? {}
    Object.assign(ruleForm, {
      id: rule.id, name: rule.name, type: rule.type, enabled: rule.enabled, severity: rule.severity,
      activity: c.activity ?? 'any', severity_max: c.severity_max ?? -1, q: c.q ?? '', group_by: rule.group_by ?? 'none',
      threshold: rule.threshold, window: rule.window_minutes, cooldown: rule.cooldown_minutes, channel_ids: [...(rule.channel_ids ?? [])],
    })
  }
  ruleDialog.value = true
}

function applyTemplate() {
  const item = TEMPLATES[template.value]
  if (!item) return
  Object.assign(ruleForm, blankRule(), { id: ruleForm.id, enabled: ruleForm.enabled, channel_ids: ruleForm.channel_ids }, item.values)
  if (!ruleForm.name.trim()) ruleForm.name = t(item.key)
}

function rulePayload() {
  const conditions: Record<string, unknown> = {}
  if (ruleForm.type === 'event_threshold') {
    if (ruleForm.activity && ruleForm.activity !== 'any') conditions.activity = ruleForm.activity
    if (ruleForm.severity_max >= 0) conditions.severity_max = ruleForm.severity_max
    if (ruleForm.q.trim()) conditions.q = ruleForm.q.trim()
  }
  return {
    name: ruleForm.name.trim(),
    type: ruleForm.type,
    enabled: ruleForm.enabled,
    severity: ruleForm.severity,
    conditions,
    group_by: ruleForm.type === 'event_threshold' && ruleForm.group_by !== 'none' ? ruleForm.group_by : null,
    threshold: Number(ruleForm.threshold),
    window_minutes: ruleForm.type === 'event_threshold' ? Number(ruleForm.window) : 5,
    cooldown_minutes: ruleForm.type === 'event_threshold' ? Number(ruleForm.cooldown) : 0,
    channel_ids: ruleForm.channel_ids,
  }
}

async function saveRule() {
  if (saving.value) return
  saving.value = true
  ruleErrors.value = {}
  try {
    const url = ruleForm.id ? `/api/alert-rules/${ruleForm.id}` : '/api/alert-rules'
    await apiRequest(url, { method: ruleForm.id ? 'PUT' : 'POST', body: JSON.stringify(rulePayload()) })
    ruleDialog.value = false
    toast.add({ severity: 'success', summary: t('alerts.toast.saved'), life: 2500 })
    await load()
  } catch (cause) {
    if (!applyErrors(cause)) fail(cause)
  } finally {
    saving.value = false
  }
}

async function toggleRule(rule: AlertRuleRow, enabled: boolean) {
  const previous = rule.enabled
  rule.enabled = enabled
  try {
    await apiRequest(`/api/alert-rules/${rule.id}`, {
      method: 'PUT',
      body: JSON.stringify({
        name: rule.name, type: rule.type, enabled, severity: rule.severity, conditions: rule.conditions ?? {},
        group_by: rule.group_by, threshold: rule.threshold, window_minutes: rule.window_minutes,
        cooldown_minutes: rule.cooldown_minutes, channel_ids: rule.channel_ids ?? [],
      }),
    })
  } catch (cause) {
    rule.enabled = previous
    fail(cause)
  }
}

function askDeleteRule(rule: AlertRuleRow) {
  confirm.require({
    header: t('alerts.rule.deleteTitle', { name: rule.name }),
    message: t('alerts.rule.deleteBody'),
    icon: 'pi pi-trash',
    rejectProps: { label: t('common.cancel'), severity: 'secondary', variant: 'text' },
    acceptProps: { label: t('common.delete'), severity: 'danger' },
    accept: async () => {
      try {
        await apiRequest(`/api/alert-rules/${rule.id}`, { method: 'DELETE' })
        toast.add({ severity: 'success', summary: t('alerts.toast.deleted'), life: 2500 })
        await load()
      } catch (cause) {
        fail(cause)
      }
    },
  })
}

function ruleSummary(rule: AlertRuleRow): string {
  if (rule.type === 'device_offline') return t('alerts.rule.summaryOffline', { minutes: n(rule.threshold) })
  const parts = [t('alerts.rule.summaryThreshold', { count: n(rule.threshold), minutes: n(rule.window_minutes) })]
  const c = rule.conditions ?? {}
  if (c.activity) parts.push(t(`ev.activity.${c.activity}` as MessageKey))
  if (c.q) parts.push(`«${c.q}»`)
  if (rule.group_by) parts.push(t(`alerts.rule.group.${rule.group_by}` as MessageKey))
  return parts.join(' · ')
}

// ---------------- channels ----------------
interface ChannelForm {
  id: number | null
  name: string
  type: 'telegram' | 'email' | 'webhook'
  enabled: boolean
  bot_token: string
  chat_id: string
  api_base: string
  proxy: string
  to: string
  url: string
  secret: string
}

const blankChannel = (): ChannelForm => ({ id: null, name: '', type: 'telegram', enabled: true, bot_token: '', chat_id: '', api_base: '', proxy: '', to: '', url: '', secret: '' })
const channelDialog = ref(false)
const channelForm = ref<ChannelForm>(blankChannel())
const channelTypeOptions = computed(() => (['telegram', 'email', 'webhook'] as const).map((value) => ({ label: t(`alerts.channel.type.${value}` as MessageKey), value })))
const testingId = ref<number | null>(null)
const isTelegram = computed(() => channelForm.value.type === 'telegram')
const isEmail = computed(() => channelForm.value.type === 'email')

function openChannel(channel?: ChannelRow) {
  ruleErrors.value = {}
  if (!channel) {
    channelForm.value = blankChannel()
  } else {
    const c = channel.config
    channelForm.value = {
      ...blankChannel(),
      id: channel.id, name: channel.name, type: channel.type, enabled: channel.enabled,
      chat_id: String(c.chat_id ?? ''), api_base: String(c.api_base ?? ''), proxy: String(c.proxy ?? ''),
      to: Array.isArray(c.to) ? c.to.join(', ') : '', url: String(c.url ?? ''),
    }
  }
  channelDialog.value = true
}

function channelPayload() {
  const base = { name: channelForm.value.name.trim(), enabled: channelForm.value.enabled, ...(channelForm.value.id ? {} : { type: channelForm.value.type }) }
  if (channelForm.value.type === 'telegram') {
    return { ...base, config: { bot_token: channelForm.value.bot_token.trim(), chat_id: channelForm.value.chat_id.trim(), api_base: channelForm.value.api_base.trim() || null, proxy: channelForm.value.proxy.trim() || null } }
  }
  if (channelForm.value.type === 'email') {
    return { ...base, config: { to: channelForm.value.to.split(',').map((item) => item.trim()).filter(Boolean) } }
  }
  return { ...base, config: { url: channelForm.value.url.trim(), secret: channelForm.value.secret.trim() } }
}

async function saveChannel() {
  if (saving.value) return
  saving.value = true
  ruleErrors.value = {}
  try {
    const url = channelForm.value.id ? `/api/notification-channels/${channelForm.value.id}` : '/api/notification-channels'
    await apiRequest(url, { method: channelForm.value.id ? 'PUT' : 'POST', body: JSON.stringify(channelPayload()) })
    channelDialog.value = false
    toast.add({ severity: 'success', summary: t('alerts.toast.saved'), life: 2500 })
    await load()
  } catch (cause) {
    if (!applyErrors(cause)) fail(cause)
  } finally {
    saving.value = false
  }
}

async function testChannel(channel: ChannelRow) {
  testingId.value = channel.id
  try {
    await apiRequest(`/api/notification-channels/${channel.id}/test`, { method: 'POST' })
    toast.add({ severity: 'success', summary: t('alerts.channel.testOk'), life: 3500 })
  } catch (cause) {
    const detail = cause instanceof Error ? cause.message : ''
    toast.add({ severity: 'error', summary: t('common.error'), detail: t('alerts.channel.testFail', { detail }), life: 8000 })
  } finally {
    testingId.value = null
  }
}

function askDeleteChannel(channel: ChannelRow) {
  confirm.require({
    header: t('alerts.channel.deleteTitle', { name: channel.name }),
    message: t('alerts.channel.deleteBody'),
    icon: 'pi pi-trash',
    rejectProps: { label: t('common.cancel'), severity: 'secondary', variant: 'text' },
    acceptProps: { label: t('common.delete'), severity: 'danger' },
    accept: async () => {
      try {
        await apiRequest(`/api/notification-channels/${channel.id}`, { method: 'DELETE' })
        toast.add({ severity: 'success', summary: t('alerts.toast.deleted'), life: 2500 })
        await load()
      } catch (cause) {
        fail(cause)
      }
    },
  })
}
</script>

<template>
  <div class="space-y-6">
    <PageHeader :title="t('alerts.title')" :subtitle="t('alerts.subtitle')">
      <span v-if="openCount > 0" class="rounded-full border border-(--sev-critical) px-3 py-1 text-sm font-semibold text-(--sev-critical)">{{ t('alerts.open', { n: n(openCount) }) }}</span>
      <Button v-if="tab === 'rules'" :label="t('alerts.rule.add')" icon="pi pi-plus" @click="openRule()" />
      <Button v-if="tab === 'channels'" :label="t('alerts.channel.add')" icon="pi pi-plus" @click="openChannel()" />
      <Button :label="t('common.refresh')" icon="pi pi-refresh" severity="secondary" variant="outlined" :loading="loading" @click="load" />
    </PageHeader>

    <SelectButton v-if="tabOptions.length > 1" v-model="tab" :options="tabOptions" option-label="label" option-value="value" :allow-empty="false" />

    <p v-if="pageError" class="rounded-lg border border-(--bad) px-4 py-3 text-(--bad)" role="alert">{{ pageError }}</p>

    <!-- History -->
    <section v-if="tab === 'history'" class="panel overflow-x-auto">
      <EmptyState v-if="!loading && alerts.length === 0" icon="pi-bell" :title="t('alerts.empty.history')" :body="t('alerts.empty.historyBody')" />
      <table v-else class="w-full min-w-[44rem] text-start text-sm">
        <thead class="text-(--app-muted)">
          <tr class="border-b border-(--app-border)">
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.time') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.severity') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.title') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.count') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.status') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.sent') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="alert in alerts" :key="alert.id" class="border-b border-(--app-border) align-top last:border-0">
            <td class="mono whitespace-nowrap px-4 py-3" dir="ltr">{{ formatDateTime(alert.fired_at) }}</td>
            <td class="px-4 py-3">
              <span class="rounded-md border px-2 py-0.5 text-xs font-semibold" :style="{ color: severityColor[alert.severity], borderColor: severityColor[alert.severity] }">{{ t(`alerts.sev.${alert.severity}` as MessageKey) }}</span>
            </td>
            <td class="px-4 py-3">
              <div class="font-semibold">{{ alert.title }}</div>
              <div class="mt-1 whitespace-pre-line text-xs leading-relaxed text-(--app-muted)">{{ alert.body }}</div>
            </td>
            <td class="px-4 py-3 tabular-nums">{{ n(alert.count) }}</td>
            <td class="whitespace-nowrap px-4 py-3">{{ t(`alerts.status.${alert.status}` as MessageKey) }}</td>
            <td class="px-4 py-3">
              <span v-if="alert.notified" class="text-(--good)"><i class="pi pi-check" aria-hidden="true" /> {{ t('alerts.sent.yes') }}</span>
              <span v-else class="text-(--bad)" :title="alert.notify_error ?? ''"><i class="pi pi-exclamation-triangle" aria-hidden="true" /> {{ t('alerts.sent.no') }}</span>
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <!-- Rules -->
    <section v-if="tab === 'rules'" class="panel overflow-x-auto">
      <EmptyState v-if="!loading && rules.length === 0" icon="pi-sliders-h" :title="t('alerts.empty.rules')" :body="t('alerts.empty.rulesBody')">
        <Button :label="t('alerts.rule.add')" icon="pi pi-plus" @click="openRule()" />
      </EmptyState>
      <table v-else class="w-full min-w-[40rem] text-sm">
        <thead class="text-(--app-muted)">
          <tr class="border-b border-(--app-border)">
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.name') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.condition') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.severity') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.enabled') }}</th>
            <th class="px-4 py-3" />
          </tr>
        </thead>
        <tbody>
          <tr v-for="rule in rules" :key="rule.id" class="border-b border-(--app-border) last:border-0">
            <td class="px-4 py-3 font-semibold">{{ rule.name }}</td>
            <td class="px-4 py-3 text-(--app-muted)">{{ ruleSummary(rule) }}</td>
            <td class="px-4 py-3"><span :style="{ color: severityColor[rule.severity] }" class="font-semibold">{{ t(`alerts.sev.${rule.severity}` as MessageKey) }}</span></td>
            <td class="px-4 py-3"><ToggleSwitch :model-value="rule.enabled" :aria-label="t('alerts.col.enabled')" @update:model-value="(value: boolean) => toggleRule(rule, value)" /></td>
            <td class="whitespace-nowrap px-4 py-3 text-end">
              <Button icon="pi pi-pencil" severity="secondary" variant="text" rounded :aria-label="t('alerts.edit')" @click="openRule(rule)" />
              <Button icon="pi pi-trash" severity="danger" variant="text" rounded :aria-label="t('common.delete')" @click="askDeleteRule(rule)" />
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <!-- Channels -->
    <section v-if="tab === 'channels'" class="panel overflow-x-auto">
      <EmptyState v-if="!loading && channels.length === 0" icon="pi-send" :title="t('alerts.empty.channels')" :body="t('alerts.empty.channelsBody')">
        <Button :label="t('alerts.channel.add')" icon="pi pi-plus" @click="openChannel()" />
      </EmptyState>
      <table v-else class="w-full min-w-[34rem] text-sm">
        <thead class="text-(--app-muted)">
          <tr class="border-b border-(--app-border)">
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.name') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.type') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('alerts.col.enabled') }}</th>
            <th class="px-4 py-3" />
          </tr>
        </thead>
        <tbody>
          <tr v-for="channel in channels" :key="channel.id" class="border-b border-(--app-border) last:border-0">
            <td class="px-4 py-3 font-semibold">{{ channel.name }}</td>
            <td class="px-4 py-3 text-(--app-muted)">{{ t(`alerts.channel.type.${channel.type}` as MessageKey) }}</td>
            <td class="px-4 py-3">{{ channel.enabled ? '✓' : '—' }}</td>
            <td class="whitespace-nowrap px-4 py-3 text-end">
              <Button :label="t('alerts.channel.test')" icon="pi pi-send" size="small" severity="secondary" variant="outlined" :loading="testingId === channel.id" @click="testChannel(channel)" />
              <Button icon="pi pi-pencil" severity="secondary" variant="text" rounded :aria-label="t('alerts.edit')" @click="openChannel(channel)" />
              <Button icon="pi pi-trash" severity="danger" variant="text" rounded :aria-label="t('common.delete')" @click="askDeleteChannel(channel)" />
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <!-- Rule dialog -->
    <Dialog v-model:visible="ruleDialog" modal :header="ruleForm.id ? t('alerts.rule.edit') : t('alerts.rule.add')" :style="{ width: 'min(94vw, 36rem)' }">
      <form class="space-y-4" novalidate @submit.prevent="saveRule">
        <div v-if="!ruleForm.id" class="space-y-1.5">
          <label for="rule-template" class="text-sm font-semibold">{{ t('alerts.tpl.title') }}</label>
          <Select id="rule-template" v-model="template" :options="templateOptions" option-label="label" option-value="value" class="w-full" @change="applyTemplate" />
        </div>
        <div class="space-y-1.5">
          <label for="rule-name" class="text-sm font-semibold">{{ t('alerts.rule.name') }}</label>
          <InputText id="rule-name" v-model="ruleForm.name" class="w-full" maxlength="160" :invalid="!!ruleErrors.name" />
          <p v-if="ruleErrors.name" class="text-xs text-(--bad)">{{ ruleErrors.name }}</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
          <div class="space-y-1.5">
            <label for="rule-type" class="text-sm font-semibold">{{ t('alerts.rule.type') }}</label>
            <Select id="rule-type" v-model="ruleForm.type" :options="typeOptions" option-label="label" option-value="value" class="w-full" />
          </div>
          <div class="space-y-1.5">
            <label for="rule-severity" class="text-sm font-semibold">{{ t('alerts.rule.severity') }}</label>
            <Select id="rule-severity" v-model="ruleForm.severity" :options="severityOptions" option-label="label" option-value="value" class="w-full" />
          </div>
        </div>

        <template v-if="ruleForm.type === 'event_threshold'">
          <div class="grid gap-4 sm:grid-cols-2">
            <div class="space-y-1.5">
              <label for="rule-activity" class="text-sm font-semibold">{{ t('alerts.rule.activity') }}</label>
              <Select id="rule-activity" v-model="ruleForm.activity" :options="activityOptions" option-label="label" option-value="value" class="w-full" />
            </div>
            <div class="space-y-1.5">
              <label for="rule-sevmax" class="text-sm font-semibold">{{ t('alerts.rule.sevmax') }}</label>
              <Select id="rule-sevmax" v-model="ruleForm.severity_max" :options="sevmaxOptions" option-label="label" option-value="value" class="w-full" />
            </div>
          </div>
          <div class="grid gap-4 sm:grid-cols-2">
            <div class="space-y-1.5">
              <label for="rule-q" class="text-sm font-semibold">{{ t('alerts.rule.contains') }}</label>
              <InputText id="rule-q" v-model="ruleForm.q" class="w-full" maxlength="200" />
            </div>
            <div class="space-y-1.5">
              <label for="rule-group" class="text-sm font-semibold">{{ t('alerts.rule.groupBy') }}</label>
              <Select id="rule-group" v-model="ruleForm.group_by" :options="groupOptions" option-label="label" option-value="value" class="w-full" />
            </div>
          </div>
          <div class="grid gap-4 sm:grid-cols-3">
            <div class="space-y-1.5">
              <label for="rule-threshold" class="text-sm font-semibold">{{ t('alerts.rule.threshold') }}</label>
              <InputNumber id="rule-threshold" v-model="ruleForm.threshold" :min="1" :use-grouping="false" locale="en-US" fluid :invalid="!!ruleErrors.threshold" />
            </div>
            <div class="space-y-1.5">
              <label for="rule-window" class="text-sm font-semibold">{{ t('alerts.rule.window') }}</label>
              <InputNumber id="rule-window" v-model="ruleForm.window" :min="1" :use-grouping="false" locale="en-US" fluid :invalid="!!ruleErrors.window_minutes" />
            </div>
            <div class="space-y-1.5">
              <label for="rule-cooldown" class="text-sm font-semibold">{{ t('alerts.rule.cooldown') }}</label>
              <InputNumber id="rule-cooldown" v-model="ruleForm.cooldown" :min="0" :use-grouping="false" locale="en-US" fluid :invalid="!!ruleErrors.cooldown_minutes" />
            </div>
          </div>
        </template>
        <div v-else class="space-y-1.5">
          <label for="rule-offline" class="text-sm font-semibold">{{ t('alerts.rule.offlineMinutes') }}</label>
          <InputNumber id="rule-offline" v-model="ruleForm.threshold" :min="1" :use-grouping="false" locale="en-US" fluid :invalid="!!ruleErrors.threshold" />
        </div>

        <fieldset v-if="canChannels && channels.length" class="space-y-2">
          <legend class="text-sm font-semibold">{{ t('alerts.rule.channels') }}</legend>
          <label v-for="channel in channels" :key="channel.id" class="flex items-center gap-2">
            <Checkbox v-model="ruleForm.channel_ids" :value="channel.id" :input-id="`rule-channel-${channel.id}`" />
            <span>{{ channel.name }}</span>
          </label>
          <p class="text-xs text-(--app-muted)">{{ t('alerts.rule.channelsHelp') }}</p>
        </fieldset>
        <label class="flex items-center gap-2">
          <ToggleSwitch v-model="ruleForm.enabled" input-id="rule-enabled" />
          <span class="text-sm font-semibold">{{ t('alerts.rule.enabled') }}</span>
        </label>

        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" :label="t('common.cancel')" severity="secondary" variant="text" @click="ruleDialog = false" />
          <Button type="submit" :label="t('common.save')" :loading="saving" :disabled="saving || !ruleForm.name.trim()" />
        </div>
      </form>
    </Dialog>

    <!-- Channel dialog -->
    <Dialog v-model:visible="channelDialog" modal :header="channelForm.id ? t('alerts.channel.edit') : t('alerts.channel.add')" :style="{ width: 'min(94vw, 34rem)' }">
      <form class="space-y-4" novalidate @submit.prevent="saveChannel">
        <div class="space-y-1.5">
          <label for="ch-name" class="text-sm font-semibold">{{ t('alerts.channel.name') }}</label>
          <InputText id="ch-name" v-model="channelForm.name" class="w-full" maxlength="120" :invalid="!!ruleErrors.name" />
          <p v-if="ruleErrors.name" class="text-xs text-(--bad)">{{ ruleErrors.name }}</p>
        </div>
        <div v-if="!channelForm.id" class="space-y-1.5">
          <label for="ch-type" class="text-sm font-semibold">{{ t('alerts.channel.type') }}</label>
          <Select id="ch-type" v-model="channelForm.type" :options="channelTypeOptions" option-label="label" option-value="value" class="w-full" />
        </div>

        <template v-if="isTelegram">
          <div class="space-y-1.5">
            <label for="ch-token" class="text-sm font-semibold">{{ t('alerts.channel.botToken') }}</label>
            <InputText id="ch-token" v-model="channelForm.bot_token" class="mono w-full" dir="ltr" autocomplete="off" :placeholder="channelForm.id ? t('alerts.channel.botTokenKeep') : ''" :invalid="!!ruleErrors['config.bot_token']" />
            <p v-if="ruleErrors['config.bot_token']" class="text-xs text-(--bad)">{{ ruleErrors['config.bot_token'] }}</p>
          </div>
          <div class="space-y-1.5">
            <label for="ch-chat" class="text-sm font-semibold">{{ t('alerts.channel.chatId') }}</label>
            <InputText id="ch-chat" v-model="channelForm.chat_id" class="mono w-full" dir="ltr" :invalid="!!ruleErrors['config.chat_id']" />
            <p v-if="ruleErrors['config.chat_id']" class="text-xs text-(--bad)">{{ ruleErrors['config.chat_id'] }}</p>
          </div>
          <div class="space-y-1.5">
            <label for="ch-base" class="text-sm font-semibold">{{ t('alerts.channel.apiBase') }}</label>
            <InputText id="ch-base" v-model="channelForm.api_base" class="mono w-full" dir="ltr" placeholder="https://api.telegram.org" :invalid="!!ruleErrors['config.api_base']" />
            <p class="text-xs text-(--app-muted)">{{ t('alerts.channel.apiBaseHelp') }}</p>
          </div>
          <div class="space-y-1.5">
            <label for="ch-proxy" class="text-sm font-semibold">{{ t('alerts.channel.proxy') }}</label>
            <InputText id="ch-proxy" v-model="channelForm.proxy" class="mono w-full" dir="ltr" placeholder="socks5://127.0.0.1:1080" />
          </div>
        </template>

        <template v-else-if="isEmail">
          <div class="space-y-1.5">
            <label for="ch-to" class="text-sm font-semibold">{{ t('alerts.channel.recipients') }}</label>
            <InputText id="ch-to" v-model="channelForm.to" class="mono w-full" dir="ltr" placeholder="ops@example.com, noc@example.com" :invalid="!!ruleErrors['config.to']" />
            <p v-if="ruleErrors['config.to']" class="text-xs text-(--bad)">{{ ruleErrors['config.to'] }}</p>
            <p class="text-xs text-(--app-muted)">{{ t('alerts.channel.emailNote') }}</p>
          </div>
        </template>

        <template v-else>
          <div class="space-y-1.5">
            <label for="ch-url" class="text-sm font-semibold">{{ t('alerts.channel.url') }}</label>
            <InputText id="ch-url" v-model="channelForm.url" class="mono w-full" dir="ltr" placeholder="https://" :invalid="!!ruleErrors['config.url']" />
            <p v-if="ruleErrors['config.url']" class="text-xs text-(--bad)">{{ ruleErrors['config.url'] }}</p>
          </div>
          <div class="space-y-1.5">
            <label for="ch-secret" class="text-sm font-semibold">{{ t('alerts.channel.secret') }}</label>
            <InputText id="ch-secret" v-model="channelForm.secret" class="mono w-full" dir="ltr" autocomplete="off" :placeholder="channelForm.id ? t('alerts.channel.secretKeep') : ''" />
          </div>
        </template>

        <label class="flex items-center gap-2">
          <ToggleSwitch v-model="channelForm.enabled" input-id="ch-enabled" />
          <span class="text-sm font-semibold">{{ t('alerts.rule.enabled') }}</span>
        </label>

        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" :label="t('common.cancel')" severity="secondary" variant="text" @click="channelDialog = false" />
          <Button type="submit" :label="t('common.save')" :loading="saving" :disabled="saving || !channelForm.name.trim()" />
        </div>
      </form>
    </Dialog>
  </div>
</template>
