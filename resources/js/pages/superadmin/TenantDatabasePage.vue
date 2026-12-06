<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import PageHeader from '@/components/ui/PageHeader.vue';
import ErrorState from '@/components/ui/ErrorState.vue';
import AppIcon from '@/components/ui/AppIcon.vue';
import { platformApi } from '@/services/api';
import { useAsync } from '@/composables/useAsync';
import { formatNumber, openFile } from '@/utils/format';

const route = useRoute();
const id = computed(() => route.params.id);
const { data: tables, loading, error, run } = useAsync(() => platformApi.databaseTables(id.value), { immediate: true });

const table = ref(null);
const page = ref(1);
const q = ref('');
const result = ref(null);
const rowsLoading = ref(false);
const rowsError = ref(null);
let timer = null;

const tenantName = computed(() => tables.value?.meta?.tenant ?? '');
const list = computed(() => (Array.isArray(tables.value) ? tables.value : tables.value?.data ?? []));

async function loadRows() {
  if (!table.value) return;
  rowsLoading.value = true;
  rowsError.value = null;
  try {
    result.value = await platformApi.databaseRows(id.value, table.value, { page: page.value, q: q.value || undefined, per_page: 50 });
  } catch (e) {
    rowsError.value = e;
  } finally {
    rowsLoading.value = false;
  }
}

function pick(name) {
  table.value = name;
  page.value = 1;
  q.value = '';
  loadRows();
}

watch(q, () => {
  clearTimeout(timer);
  timer = setTimeout(() => { page.value = 1; loadRows(); }, 350);
});

const meta = computed(() => result.value?.meta);
const cell = (v) => (v === null || v === undefined ? '—' : String(v));
</script>

<template>
  <div class="space-y-6">
    <PageHeader :title="`Base de données${tenantName ? ' · ' + tenantName : ''}`" subtitle="Lecture seule. Les mots de passe, jetons et codes d’accès sont masqués ; chaque consultation est journalisée.">
      <template #actions>
        <button type="button" class="btn btn-secondary" @click="openFile(platformApi.databaseExportPath(id))"><AppIcon name="download" class="size-4" />Tout exporter (ZIP)</button>
      </template>
    </PageHeader>

    <div v-if="error" class="card"><ErrorState :message="error.message" @retry="run" /></div>
    <div v-else class="grid gap-4 lg:grid-cols-[18rem_1fr]">
      <aside class="card max-h-[70vh] overflow-y-auto p-2">
        <div v-if="loading" class="skeleton h-40" />
        <button v-for="t in list" :key="t.name" type="button" class="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left text-sm hover:bg-ground" :class="table === t.name ? 'bg-brand-50 font-semibold text-brand-700' : ''" @click="pick(t.name)">
          <span class="truncate">{{ t.name }}</span>
          <span class="ml-2 shrink-0 text-xs text-muted">{{ formatNumber(t.rows) }}</span>
        </button>
      </aside>

      <section class="card min-w-0 p-4">
        <p v-if="!table" class="py-12 text-center text-muted">Choisissez une table à gauche.</p>
        <template v-else>
          <div class="mb-3 flex flex-wrap items-center gap-2">
            <h2 class="card-title mr-auto">{{ table }}</h2>
            <input v-model="q" type="search" class="input w-56" placeholder="Rechercher…" aria-label="Rechercher dans la table">
            <button type="button" class="btn btn-sm btn-secondary" @click="openFile(platformApi.databaseTableExportPath(id, table))"><AppIcon name="download" class="size-4" />CSV</button>
          </div>
          <div v-if="rowsError" class="py-6"><ErrorState :message="rowsError.message" @retry="loadRows" /></div>
          <div v-else class="overflow-x-auto">
            <table class="w-full text-left text-xs">
              <thead>
                <tr class="border-b border-line">
                  <th v-for="c in result?.columns ?? []" :key="c.name" class="whitespace-nowrap px-2 py-2 font-semibold">{{ c.name }}<span class="ml-1 font-normal text-muted">{{ c.type }}</span></th>
                </tr>
              </thead>
              <tbody :class="rowsLoading ? 'opacity-50' : ''">
                <tr v-for="(row, i) in result?.rows ?? []" :key="i" class="border-b border-line/60 align-top">
                  <td v-for="c in result.columns" :key="c.name" class="max-w-[22rem] truncate px-2 py-1.5" :title="cell(row[c.name])">{{ cell(row[c.name]) }}</td>
                </tr>
                <tr v-if="result && !result.rows.length"><td :colspan="result.columns.length" class="py-8 text-center text-muted">Aucune ligne.</td></tr>
              </tbody>
            </table>
          </div>
          <div v-if="meta" class="mt-3 flex items-center justify-between text-sm text-muted">
            <span>{{ formatNumber(meta.total) }} ligne(s)</span>
            <span class="flex items-center gap-2">
              <button type="button" class="btn btn-sm btn-ghost" :disabled="meta.page <= 1" @click="page--; loadRows()">Précédent</button>
              Page {{ meta.page }} / {{ meta.last_page }}
              <button type="button" class="btn btn-sm btn-ghost" :disabled="meta.page >= meta.last_page" @click="page++; loadRows()">Suivant</button>
            </span>
          </div>
        </template>
      </section>
    </div>
  </div>
</template>
