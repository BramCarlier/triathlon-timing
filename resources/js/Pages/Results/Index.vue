<script setup lang="ts">
import Icon from '../../Components/Icon.vue';
import { tr } from '../../i18n';
import { usePermissions } from '../../Composables/usePermissions';
const can = usePermissions();
import ResultSplits from '../../Components/ResultSplits.vue';
import CheckpointTime from '../../Components/CheckpointTime.vue';
import Bib from '../../Components/Bib.vue';
import SortableHeader from '../../Components/SortableHeader.vue';
import { useResultSorting } from '../../Composables/useResultSorting';
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue';
import { useRaceRefresh } from '../../Composables/useRaceRefresh';
import { Head, usePage, router } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import { formatDuration, bibLabel } from '../../lib';
import { formatDate } from '../../presentation';
import type { Checkpoint, PageProps, Race } from '../../types';
interface Row {
  id: number;
  place: number | null;
  provisional_place?: number | null;
  result_status: string;
  bib_number: string | null;
  type: string;
  name: string;
  category?: string;
  members: Array<{ discipline: string; name: string }>;
  splits: Array<{ checkpoint_id: number; checkpoint: string; elapsed_ms: number | null; split_ms: number | null; place: number | null }>;
  total_ms: number | null;
  gap_ms: number | null;
  finished: boolean;
}
const props = defineProps<{
  race: Race & { checkpoints: Checkpoint[] };
  results: Row[];
  categories: string[];
  filters: { type?: string; category?: string; status?: string };
  publicationReview?: Array<{
    entry_id: number;
    bib: string | null;
    name: string;
    automatic_dnf: boolean;
    missing: string[];
    out_of_order: string[];
    corrections: number;
  }> | null;
  publicMode?: boolean;
  pdfUrl?: string;
}>();
const page = usePage<PageProps>();
const precision = ref<2 | 3>(2);
const expanded = ref<number[]>([]);
const view = ref<'table' | 'cards'>('table');
const display = ref(false),
  rotate = ref(true),
  pageNumber = ref(0);
const filters = ref({ type: props.filters.type ?? '', category: props.filters.category ?? '', status: props.filters.status ?? '' });
watch(filters, () => router.get(page.url.split('?')[0], filters.value, { preserveState: true, preserveScroll: true, replace: true }), {
  deep: true,
});
const exportQuery = computed(() => new URLSearchParams(filters.value).toString());
const canExport = computed(() => !props.publicMode && can('results.export'));
const checkpoints = computed(() =>
  props.race.checkpoints
    .filter(cp => cp.kind !== 'start')
    .slice()
    .sort((a, b) => a.sequence - b.sequence),
);
const { sortKey, sortDirection, sortedRows, sortBy } = useResultSorting(() => props.results);
watch([sortKey, sortDirection], () => {
  pageNumber.value = 0;
});
const pages = computed(() => Math.max(1, Math.ceil(props.results.length / 10)));
const visibleRows = computed(() =>
  display.value
    ? sortedRows.value.slice((pageNumber.value % pages.value) * 10, (pageNumber.value % pages.value) * 10 + 10)
    : sortedRows.value,
);
const toggleRow = (id: number) =>
  (expanded.value = expanded.value.includes(id) ? expanded.value.filter(value => value !== id) : [...expanded.value, id]);
const toggleDisplay = () => {
  display.value = !display.value;
  pageNumber.value = 0;
};
const screenError = ref('');
const fullscreen = async () => {
  try {
    if (document.fullscreenElement) await document.exitFullscreen();
    else await document.documentElement.requestFullscreen();
  } catch {
    screenError.value = tr('Fullscreen is not available in this browser. Display mode still works.');
  }
};
let rotation: number | undefined;
onMounted(() => {
  rotation = window.setInterval(() => {
    if (display.value && rotate.value) pageNumber.value = (pageNumber.value + 1) % pages.value;
  }, 15000);
});
onBeforeUnmount(() => window.clearInterval(rotation));
useRaceRefresh(() => ['race', 'results', 'categories', 'publicationReview']);
</script>
<template>
  <Head :title="`${race.name} · ${$t('Results')}`" />
  <AppLayout :title="`${race.name} · ${$t('Results')}`" :public-view="publicMode" :display-mode="display">
    <div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
      <div>
        <span class="badge" :data-status="race.status">
          {{ race.finished_at ? $t('Race closed') : race.started_at ? $t('Live results') : $t('Awaiting start') }}
        </span>
        <p class="mt-2 text-sm muted">
          {{ formatDate(race.event_date) }} {{ $t('· Updates automatically.') }}
          {{ race.finished_at ? $t('Corrections may still change results.') : '' }}
        </p>
      </div>
      <div v-if="display" class="flex flex-wrap gap-2">
        <button class="btn-primary" @click="toggleDisplay">
          <Icon name="compress" />
          {{ $t('Exit display mode') }}
        </button>
        <button class="btn-icon" :aria-label="$t('Toggle fullscreen')" :title="$t('Toggle fullscreen')" @click="fullscreen">
          <Icon name="expand" />
        </button>
      </div>
    </div>
    <p v-if="screenError" role="status" class="mb-4 text-warning">{{ screenError }}</p>
    <details v-if="publicationReview && !publicMode && !display" class="panel-pad mb-4">
      <summary class="cursor-pointer font-semibold">{{ $t('Review before posting results') }} ({{ publicationReview.length }})</summary>
      <p class="mt-2 text-sm muted">{{ $t('Ask each checkpoint to confirm that its phones have no pending taps before publishing.') }}</p>
      <p v-if="!publicationReview.length" class="mt-2 text-sm">{{ $t('No timing exceptions found in the records on the server.') }}</p>
      <ul v-else class="mt-2 divide-y divide-outline">
        <li v-for="row in publicationReview" :key="row.entry_id" class="py-2 text-sm">
          <strong>{{ row.bib ? `#${row.bib} · ` : '' }}{{ row.name }}</strong>
          <div v-if="row.automatic_dnf">{{ $t('Automatically marked DNF') }}</div>
          <div v-if="row.missing.length">{{ $t('Missing required checkpoints') }}: {{ row.missing.map(cp => $t(cp)).join(', ') }}</div>
          <div v-if="row.out_of_order.length">
            {{ $t('Times out of checkpoint order') }}: {{ row.out_of_order.map(cp => $t(cp)).join(', ') }}
          </div>
          <div v-if="row.corrections">{{ $t('Recorded corrections or voids: :count', { count: row.corrections }) }}</div>
        </li>
      </ul>
    </details>

    <section v-show="!display" class="panel-pad mb-4 grid gap-3 sm:grid-cols-3" :aria-label="$t('Result filters')">
      <label class="label">
        {{ $t('Participant type') }}
        <select v-model="filters.type" class="field">
          <option value="">{{ $t('All types') }}</option>
          <option value="solo">{{ $t('Solo') }}</option>
          <option value="relay">{{ $t('Relay') }}</option>
        </select>
      </label>
      <label class="label">
        {{ $t('Category') }}
        <select v-model="filters.category" class="field">
          <option value="">{{ $t('All categories') }}</option>
          <option v-for="category in categories" :key="category">{{ category }}</option>
        </select>
      </label>
      <label class="label">
        {{ $t('Result status') }}
        <select v-model="filters.status" class="field">
          <option value="">{{ $t('All statuses') }}</option>
          <option value="FINISHED">{{ $t('FINISHED') }}</option>
          <option value="IN PROGRESS">{{ $t('IN PROGRESS') }}</option>
          <option>DNS</option>
          <option>DNF</option>
          <option>DSQ</option>
        </select>
      </label>
      <p class="muted text-xs sm:col-span-3">
        {{
          $t(
            'Places and gaps apply to the selected group. Equal total milliseconds share a place (1, 1, 3). DNS has no recorded times. DNF and DSQ keep their timings but receive no place.',
          )
        }}
      </p>
    </section>
    <div v-if="!display" class="mb-4 flex flex-wrap gap-2">
      <div class="flex gap-2 self-start" role="group" :aria-label="$t('Results view')">
        <button
          type="button"
          :class="view === 'table' ? 'btn-primary' : 'btn-secondary'"
          :aria-pressed="view === 'table'"
          @click="view = 'table'"
        >
          <Icon name="table" />
          {{ $t('Table') }}
        </button>
        <button
          type="button"
          :class="view === 'cards' ? 'btn-primary' : 'btn-secondary'"
          :aria-pressed="view === 'cards'"
          @click="view = 'cards'"
        >
          <Icon name="list" />
          {{ $t('Cards') }}
        </button>
      </div>
      <details class="relative">
        <summary class="btn-secondary list-none">
          <Icon name="display" />
          {{ $t('Display options') }}
        </summary>
        <div
          class="absolute left-0 z-30 mt-2 w-80 max-w-[calc(100vw-2rem)] space-y-3 rounded-lg border border-outline bg-surface p-4 shadow-2xl"
        >
          <label class="label">
            {{ $t('Timing precision') }}
            <select v-model="precision" class="field mt-1">
              <option :value="2">{{ $t('Hundredths (0.01 s)') }}</option>
              <option :value="3">{{ $t('Milliseconds (0.001 s)') }}</option>
            </select>
          </label>
          <p class="text-xs muted">{{ $t('Places always use full millisecond precision.') }}</p>
          <button class="btn-primary w-full" @click="toggleDisplay">
            <Icon name="display" />
            {{ $t('Large-screen display') }}
          </button>
        </div>
      </details>
      <a
        v-if="publicMode || canExport"
        :href="publicMode ? pdfUrl : `/races/${race.id}/results.pdf`"
        class="btn-secondary self-start"
        :title="$t('Download all participants and checkpoints in landscape format.')"
      >
        <Icon name="file-pdf" />
        {{ $t('Download complete results (PDF)') }}
      </a>
      <details v-if="canExport" class="relative">
        <summary class="btn-secondary list-none">
          <Icon name="download" />
          {{ $t('Export') }}
        </summary>
        <div
          class="absolute right-0 z-30 mt-2 grid w-48 gap-2 rounded-lg border border-outline bg-surface p-3 shadow-2xl sm:left-0 sm:right-auto"
        >
          <a :href="`/races/${race.id}/results.csv?${exportQuery}`" class="btn-secondary">
            <Icon name="file-csv" />
            {{ $t('CSV') }}
          </a>
          <a :href="`/races/${race.id}/results.xlsx?${exportQuery}`" class="btn-secondary">
            <Icon name="file-excel" />
            {{ $t('Excel') }}
          </a>
        </div>
      </details>
    </div>
    <div v-else class="mb-4 flex flex-wrap items-center gap-3">
      <label class="flex items-center gap-2">
        <input v-model="rotate" type="checkbox" />
        {{ $t('Rotate pages every 15 seconds') }}
      </label>
      <span class="text-sm muted">{{ $t('Timing precision:') }} {{ precision === 3 ? 'milliseconds' : 'hundredths' }}</span>
    </div>
    <p v-if="display" class="mb-3 text-lg font-semibold">
      {{ filters.category || $t('All categories') }} · {{ filters.type ? $t(filters.type) : $t('All participant types') }} ·
      {{ filters.status ? $t(filters.status) : $t('All statuses') }}
    </p>
    <div v-if="!display && view === 'cards'" class="mb-4 flex flex-wrap items-end gap-2">
      <div class="min-w-0 flex-1">
        <label for="results-sort" class="label">{{ $t('Sort results by') }}</label>
        <select id="results-sort" v-model="sortKey" class="field">
          <option value="place">{{ $t('Place') }}</option>
          <option value="bib_number">{{ $t('Bib number') }}</option>
          <option value="name">{{ $t('Name') }}</option>
          <option value="total_ms">{{ $t('Total time') }}</option>
          <option value="gap_ms">{{ $t('Gap to leader') }}</option>
          <option v-for="checkpoint in checkpoints" :key="checkpoint.id" :value="`checkpoint:${checkpoint.id}`">
            {{ $t(checkpoint.name) }}
          </option>
        </select>
      </div>
      <button
        type="button"
        class="btn-secondary shrink-0"
        :aria-label="sortDirection === 'asc' ? $t('Sort descending') : $t('Sort ascending')"
        @click="sortDirection = sortDirection === 'asc' ? 'desc' : 'asc'"
      >
        <Icon :name="sortDirection === 'asc' ? 'arrow-up' : 'arrow-down'" />
        {{ sortDirection === 'asc' ? $t('Ascending') : $t('Descending') }}
      </button>
    </div>
    <section
      v-if="!display && view === 'cards'"
      class="grid items-start gap-3 md:grid-cols-2 xl:grid-cols-3"
      :aria-label="$t('Race results')"
    >
      <article v-for="row in visibleRows" :key="row.id" class="panel-pad">
        <div class="flex items-start gap-3">
          <div class="shrink-0 text-center">
            <span class="block text-xs muted">{{ $t('Place') }}</span>
            <strong class="text-2xl">{{ row.place ?? '—' }}</strong>
          </div>
          <div class="min-w-0">
            <h2 class="font-bold">{{ row.name }}</h2>
            <p class="mt-1 text-sm muted">{{ bibLabel(row.bib_number) }} · {{ row.category }} · {{ $t(row.result_status) }}</p>
          </div>
        </div>
        <dl class="mt-4 grid grid-cols-1 gap-3 min-[360px]:grid-cols-2">
          <div>
            <dt class="text-xs muted">{{ $t('Total time') }}</dt>
            <dd class="tabular text-lg font-bold tabular-nums" :class="row.finished ? 'text-success' : 'text-muted'">
              {{ formatDuration(row.total_ms, precision) }}
            </dd>
          </div>
          <div>
            <dt class="text-xs muted">{{ $t('Gap to leader') }}</dt>
            <dd class="tabular">
              {{ row.gap_ms === 0 ? $t('Leader') : row.gap_ms == null ? '—' : '+' + formatDuration(row.gap_ms, precision) }}
            </dd>
          </div>
        </dl>
        <button
          class="btn-secondary mt-4 w-full"
          :aria-expanded="expanded.includes(row.id)"
          :aria-controls="`mobile-splits-${row.id}`"
          @click="toggleRow(row.id)"
        >
          <Icon :name="expanded.includes(row.id) ? 'eye-slash' : 'eye'" />
          {{ expanded.includes(row.id) ? $t('Hide splits') : $t('View splits') }}
        </button>
        <div v-if="expanded.includes(row.id)" :id="`mobile-splits-${row.id}`" class="mt-3">
          <ResultSplits :race="race" :checkpoints="checkpoints" :splits="row.splits" :precision="precision" />
          <p v-if="row.type === 'relay'" class="mt-3 text-sm muted">
            {{ row.members.map(member => `${$t(member.discipline)}: ${member.name}`).join(' · ') }}
          </p>
        </div>
      </article>
      <p v-if="!results.length" class="panel-pad muted">{{ $t('No participants match these results yet.') }}</p>
    </section>
    <p v-if="display || view === 'table'" class="mb-2 text-sm muted">
      {{ $t('Select a column header to sort; select it again to reverse the order.') }}
      <span class="sm:hidden">{{ $t('Swipe the results table sideways to see all columns.') }}</span>
    </p>
    <div
      v-if="display || view === 'table'"
      class="scroll-region panel overflow-x-auto"
      tabindex="0"
      role="region"
      :aria-label="$t('Results table')"
    >
      <table class="w-full min-w-[620px] text-left" :class="display ? 'text-xl' : 'text-sm'">
        <caption class="sr-only">
          {{ $t('Race results. Select a column header to sort; select it again to reverse the order. Official places do not change.') }}
        </caption>
        <thead class="bg-surface text-xs text-muted">
          <tr>
            <SortableHeader
              column="place"
              :label="$t('Place')"
              :sort-key="sortKey"
              :direction="sortDirection"
              class="min-w-20 p-3"
              @sort="sortBy"
            />
            <SortableHeader
              column="name"
              :label="$t('Name')"
              :sort-key="sortKey"
              :direction="sortDirection"
              class="sticky left-0 z-20 min-w-44 bg-surface p-3"
              @sort="sortBy"
            />
            <SortableHeader
              column="total_ms"
              :label="$t('Total time')"
              :sort-key="sortKey"
              :direction="sortDirection"
              class="min-w-36 p-3"
              @sort="sortBy"
            />
            <SortableHeader
              column="gap_ms"
              :label="$t('Gap to leader')"
              :sort-key="sortKey"
              :direction="sortDirection"
              class="min-w-36 p-3"
              @sort="sortBy"
            />
            <SortableHeader
              v-for="checkpoint in checkpoints"
              :key="checkpoint.id"
              :column="`checkpoint:${checkpoint.id}`"
              :label="$t(checkpoint.name)"
              :sort-key="sortKey"
              :direction="sortDirection"
              class="min-w-36 p-3"
              @sort="sortBy"
            />
            <th v-if="!display" scope="col" class="p-3">{{ $t('Checkpoints') }}</th>
          </tr>
        </thead>
        <tbody>
          <template v-for="row in visibleRows" :key="row.id">
            <tr class="border-t border-outline">
              <td class="p-3">
                <span v-if="row.place" class="display tabular text-2xl font-bold">{{ row.place }}</span>
                <span
                  v-else-if="row.provisional_place"
                  class="display tabular text-2xl font-semibold text-muted"
                  :title="$t('Provisional place while the race is running')"
                  :aria-label="$t('Provisional place :place', { place: row.provisional_place })"
                >
                  ≈{{ row.provisional_place }}
                </span>
                <span v-else class="text-muted">—</span>
              </td>
              <td class="sticky left-0 z-10 max-w-64 bg-surface p-3">
                <div class="flex items-start gap-2.5">
                  <Bib :bib="row.bib_number" small class="mt-0.5" />
                  <div class="min-w-0">
                    <div class="font-semibold break-words">{{ row.name }}</div>
                    <div class="mt-0.5 text-xs muted">{{ [row.category, $t(row.result_status)].filter(Boolean).join(' · ') }}</div>
                  </div>
                </div>
              </td>
              <td class="whitespace-nowrap p-3 display text-lg font-bold tabular" :class="row.finished ? 'text-success' : 'text-muted'">
                {{ formatDuration(row.total_ms, precision) }}
              </td>
              <td class="whitespace-nowrap p-3 tabular">
                {{ row.gap_ms === 0 ? $t('Leader') : row.gap_ms == null ? '—' : '+' + formatDuration(row.gap_ms, precision) }}
              </td>
              <td v-for="checkpoint in checkpoints" :key="checkpoint.id" class="whitespace-nowrap p-3 tabular">
                <CheckpointTime :split="row.splits.find(split => split.checkpoint_id === checkpoint.id)" :precision="precision" />
              </td>
              <td v-if="!display" class="p-3">
                <button
                  class="btn-secondary whitespace-nowrap"
                  :aria-expanded="expanded.includes(row.id)"
                  :aria-controls="`splits-${row.id}`"
                  @click="toggleRow(row.id)"
                >
                  <Icon :name="expanded.includes(row.id) ? 'eye-slash' : 'eye'" />
                  {{ expanded.includes(row.id) ? $t('Hide splits') : $t('View splits') }}
                </button>
              </td>
            </tr>
            <tr v-if="!display && expanded.includes(row.id)">
              <td :colspan="checkpoints.length + 5" class="bg-canvas p-4">
                <ResultSplits
                  :id="`splits-${row.id}`"
                  :race="race"
                  :checkpoints="checkpoints"
                  :splits="row.splits"
                  :precision="precision"
                />
                <p v-if="row.type === 'relay'" class="mt-3 text-sm muted">
                  {{ row.members.map(member => `${$t(member.discipline)}: ${member.name}`).join(' · ') }}
                </p>
              </td>
            </tr>
          </template>
          <tr v-if="!results.length">
            <td :colspan="checkpoints.length + (display ? 4 : 5)" class="p-8 text-center muted">
              {{
                filters.type || filters.category || filters.status
                  ? $t('No participants match these filters.')
                  : $t('No participants yet. Results will appear here when participants are added.')
              }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-if="display" class="mt-4 flex flex-wrap items-center justify-center gap-3">
      <button class="btn-secondary" @click="pageNumber = (pageNumber + pages - 1) % pages">
        <Icon name="chevron-left" />
        {{ $t('Previous page') }}
      </button>
      <span>{{ $t('Page :page of :pages', { page: (pageNumber % pages) + 1, pages }) }}</span>
      <button class="btn-secondary" @click="pageNumber = (pageNumber + 1) % pages">
        {{ $t('Next page') }}
        <Icon name="chevron-right" />
      </button>
    </div>
  </AppLayout>
</template>
