<script setup lang="ts" generic="T">
// A table for wide screens that turns into stacked rows on narrow ones: each cell then carries its column label,
// so nothing scrolls sideways on a phone. Cells are slots named `cell-<column key>`.
//
//   <UiTable :columns="[{ key: 'name', label: t('...') }, { key: 'role', label: t('...') }]" :rows="members" :row-key="(m) => m.id">
//     <template #cell-name="{ row }">{{ row.user?.name }}</template>
//   </UiTable>
export interface UiTableColumn {
  key: string
  label: string
  /** `end` for amounts and actions. */
  align?: 'start' | 'end'
  /** Read by screen readers but not shown as a heading (an actions column). */
  hideLabel?: boolean
}

defineProps<{
  columns: UiTableColumn[]
  rows: T[]
  rowKey: (row: T) => string
  /** What the table lists, for screen readers. */
  caption: string
}>()
</script>

<template>
  <!-- The explicit roles keep the table semantics when the narrow layout changes the display of rows and cells. -->
  <table role="table" class="block w-full border-collapse md:table">
    <caption class="sr-only">{{ caption }}</caption>
    <thead role="rowgroup" class="sr-only md:not-sr-only md:table-header-group">
      <tr role="row">
        <th
          v-for="column in columns"
          :key="column.key"
          scope="col"
          role="columnheader"
          class="border-b border-line px-2 py-3 text-caption font-semibold text-muted first:ps-0 last:pe-0"
          :class="column.align === 'end' ? 'text-end' : 'text-start'"
        >
          <span :class="{ 'sr-only': column.hideLabel }">{{ column.label }}</span>
        </th>
      </tr>
    </thead>
    <tbody role="rowgroup" class="block md:table-row-group">
      <tr v-for="row in rows" :key="rowKey(row)" role="row" class="block border-b border-line py-3 last:border-b-0 md:table-row md:py-0">
        <td
          v-for="column in columns"
          :key="column.key"
          role="cell"
          class="flex items-center justify-between gap-4 py-1.5 text-body text-ink md:table-cell md:px-2 md:py-3 md:align-middle md:first:ps-0 md:last:pe-0"
          :class="column.align === 'end' ? 'md:text-end' : 'md:text-start'"
        >
          <span v-if="!column.hideLabel" class="text-caption text-muted md:hidden" aria-hidden="true">{{ column.label }}</span>
          <span class="min-w-0 break-words" :class="column.hideLabel ? 'w-full' : ''"><slot :name="`cell-${column.key}`" :row="row" /></span>
        </td>
      </tr>
    </tbody>
  </table>
</template>
