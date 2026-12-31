<script setup lang="ts">
import type { Project } from '#layers/projects/app/types/projects'
import type { TimeDraft } from '../utils/time'

// The fields of time worked: in one row on the page, one under the other in a dialog (`narrow`).
const draft = defineModel<TimeDraft>('draft', { required: true })
defineProps<{ problemOf: (field: 'project' | 'day' | 'hours' | 'minutes' | 'note') => string | undefined; narrow?: boolean }>()
const emit = defineEmits<{ choose: [project: Project | null] }>()

const { t } = useI18n()
const { today } = useExchangeRates()
</script>

<template>
  <div class="grid grid-cols-4 items-start gap-[14px]" :class="{ 'lg:grid-cols-[2fr_1.4fr_1fr_1fr_2.2fr]': !narrow }">
    <ProjectPicker v-model="draft.project" class="col-span-4" :class="{ 'lg:col-span-1': !narrow }" :label="t('time.form.project')" required :error="problemOf('project')" @choose="emit('choose', $event)" />
    <UiField v-slot="{ id, describedBy, invalid }" class="col-span-4 sm:col-span-2" :class="{ 'lg:col-span-1': !narrow }" :label="t('time.form.day')" required :error="problemOf('day')">
      <input
        :id="id"
        v-model="draft.day"
        type="date"
        name="day"
        :min="FIRST_DUE_DAY"
        :max="today"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        class="min-h-11 w-full rounded-field border bg-ground px-4 text-body text-ink"
        :class="invalid ? 'border-danger' : 'border-muted/70'"
      >
    </UiField>
    <UiInput v-model="draft.hours" class="col-span-2 sm:col-span-1" :label="t('time.form.hours')" name="hours" inputmode="numeric" autocomplete="off" placeholder="0" :maxlength="4" :error="problemOf('hours')" />
    <UiInput v-model="draft.minutes" class="col-span-2 sm:col-span-1" :label="t('time.form.minutes')" name="minutes" inputmode="numeric" autocomplete="off" placeholder="00" :maxlength="4" :error="problemOf('minutes')" />
    <UiInput v-model="draft.note" class="col-span-4" :class="{ 'lg:col-span-1': !narrow }" :label="t('time.form.note')" name="note" autocomplete="off" :maxlength="500" :error="problemOf('note')" />
  </div>
</template>
