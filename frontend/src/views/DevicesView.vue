<script setup lang="ts">
import { ref } from 'vue'
import { FilterMatchMode } from '@primevue/core/api'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import InputText from 'primevue/inputtext'
import StatusTag from '@/components/StatusTag.vue'
import { useLocale } from '@/composables/useLocale'
import { devices } from '@/mock/data'

const { t, n, ago } = useLocale()
const filters = ref({ global: { value: null as string | null, matchMode: FilterMatchMode.CONTAINS } })
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h2 class="text-2xl font-bold">{{ t('dev.title') }}</h2>
        <p class="mt-1 text-(--app-muted)">{{ t('dev.subtitle') }}</p>
      </div>
      <Button :label="t('dev.add')" icon="pi pi-plus" />
    </div>

    <div
      class="flex items-start gap-2 rounded-lg border border-[color-mix(in_srgb,var(--beacon-amber)_40%,transparent)] bg-[color-mix(in_srgb,var(--beacon-amber)_10%,transparent)] px-4 py-2.5 text-sm"
      role="note"
    >
      <i class="pi pi-info-circle mt-0.5 text-(--beacon-amber)" />
      <span>{{ t('sample.notice') }}</span>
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
        :value="devices"
        :global-filter-fields="['name', 'hostname', 'ip', 'platform']"
        data-key="id"
        paginator
        :rows="8"
        sort-field="name"
        :sort-order="1"
        row-hover
        scrollable
        table-style="min-width: 52rem"
      >
        <template #empty>{{ t('dev.empty') }}</template>
        <Column field="name" :header="t('dev.col.name')" sortable />
        <Column field="hostname" :header="t('dev.col.host')" sortable>
          <template #body="{ data }">
            <div class="ltr-text">
              <div class="mono">{{ data.hostname }}</div>
              <div class="mono text-xs text-(--app-muted)">{{ data.ip }}</div>
            </div>
          </template>
        </Column>
        <Column field="platform" :header="t('dev.col.platform')" sortable />
        <Column field="status" :header="t('dev.col.status')" sortable>
          <template #body="{ data }"><StatusTag :status="data.status" /></template>
        </Column>
        <Column field="lastSeen" :header="t('dev.col.seen')" sortable>
          <template #body="{ data }"><span class="text-(--app-muted)">{{ ago(data.lastSeen) }}</span></template>
        </Column>
        <Column field="agentVersion" :header="t('dev.col.agent')">
          <template #body="{ data }">
            <span class="mono ltr-text">{{ data.agentVersion ?? '—' }}</span>
          </template>
        </Column>
        <Column field="sources" :header="t('dev.col.sources')" sortable>
          <template #body="{ data }"><span class="tabular-nums">{{ n(data.sources) }}</span></template>
        </Column>
      </DataTable>
    </section>
  </div>
</template>
