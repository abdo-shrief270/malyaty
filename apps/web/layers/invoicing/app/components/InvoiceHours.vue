<script setup lang="ts">
import type { TimeEntry } from '#layers/time_tracking/app/types/time'

// Chooses the hours that go on one line of the invoice. All of them are chosen at first: that is what most people want.
// When there are more than the invoice still takes (`room`), the oldest are.
const open = defineModel<boolean>('open', { default: false })
const props = defineProps<{ entries: readonly TimeEntry[]; room: number }>()
const emit = defineEmits<{ choose: [entries: TimeEntry[]] }>()

const { t } = useI18n()
const { user } = useSession()
const { duration, day } = useWorkText()

const off = ref(new Set<string>())
watch(open, (isOpen) => {
  if (isOpen) chooseAll()
})
const isLimited = computed(() => props.entries.length > props.room)
function chooseAll(): void {
  const oldestFirst = [...props.entries].sort((a, b) => a.worked_on.localeCompare(b.worked_on))
  off.value = new Set(oldestFirst.slice(props.room).map((entry) => entry.id))
}
const chosen = computed(() => props.entries.filter((entry) => !off.value.has(entry.id)))
const minutes = computed(() => chosen.value.reduce((sum, entry) => sum + entry.minutes, 0))
const labelOf = (entry: TimeEntry): string => entry.note || t('invoices.hours.no_note')
const aboutOf = (entry: TimeEntry): string => [day(entry.worked_on), duration(entry.minutes), ...(entry.user.id === user.value?.id ? [] : [isolate(entry.user.name)])].join(' · ')

function toggle(id: string, on: boolean): void {
  const now = new Set(off.value)
  if (on) now.delete(id)
  else now.add(id)
  off.value = now
}
function add(): void {
  open.value = false
  emit('choose', chosen.value)
}
</script>

<template>
  <UiDialog v-model:open="open" :title="t('invoices.hours.title')" :description="t(entries.length ? 'invoices.hours.text' : 'invoices.hours.none')">
    <div v-if="open && entries.length" class="flex flex-col" data-testid="hours">
      <UiNotice v-if="isLimited" :kind="chosen.length > room ? 'danger' : 'info'" class="mb-2" data-testid="hours-limit">{{ t(chosen.length > room ? 'invoices.hours.too_many' : 'invoices.hours.limit') }}</UiNotice>
      <UiCheckbox v-if="entries.length > 1 && !isLimited" :model-value="!off.size" :label="t('invoices.hours.all')" data-testid="hours-all" @update:model-value="off = $event ? new Set() : new Set(entries.map((entry) => entry.id))" />
      <ul class="max-h-[45dvh] divide-y divide-line overflow-y-auto">
        <li v-for="entry in entries" :key="entry.id" class="py-1" :data-hours="entry.id">
          <UiCheckbox :model-value="!off.has(entry.id)" :label="labelOf(entry)" @update:model-value="toggle(entry.id, $event as boolean)" />
          <p class="ps-9 text-caption text-muted">{{ aboutOf(entry) }}</p>
        </li>
      </ul>
    </div>
    <template #actions>
      <UiButton variant="secondary" size="sm" data-testid="hours-close" @click="open = false">{{ t('common.cancel') }}</UiButton>
      <UiButton v-if="entries.length" size="sm" :disabled="!chosen.length || chosen.length > room" data-testid="hours-add" @click="add">{{ chosen.length ? t('invoices.hours.add', { time: duration(minutes) }) : t('invoices.hours.add_none') }}</UiButton>
    </template>
  </UiDialog>
</template>
