<script setup lang="ts">
import type { PersonSide } from '../composables/usePeopleText'

// One person in one direction: who, why, how much is left and until when. It opens the page of the person, for who may
// see that.
const props = withDefaults(defineProps<{ row: PersonSide; signed?: boolean }>(), { signed: false })

const { t } = useI18n()
const localePath = useLocalePath()
const { can } = useCapabilities()
const { storyOf, dayOf } = usePeopleText()
const day = computed(() => dayOf(props.row))
</script>

<template>
  <!-- On a phone a large amount goes under the story when there is no room beside it. -->
  <UiListRow class="relative [&>:last-child]:ms-auto [&>:nth-child(2)]:min-w-32" :data-person-id="row.person.id" :data-direction="row.direction">
    <template #start><UiAvatar :name="row.person.name" /></template>
    <template #title>
      <NuxtLink v-if="can('contacts.view')" :to="localePath(`/app/contacts/${row.person.id}`)" class="after:absolute after:inset-0 after:rounded-nav focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-primary"><bdi>{{ row.person.name }}</bdi></NuxtLink>
      <bdi v-else>{{ row.person.name }}</bdi>
    </template>
    <template #caption>
      <span v-if="signed">{{ t(`dues.directions.${row.direction}.of_them`) }} · </span><span data-testid="story">{{ storyOf(row) }}</span>
    </template>
    <template #end>
      <div class="flex flex-col items-end">
        <UiMoney v-for="{ remaining } in row.side.amounts" :key="remaining.currency" v-bind="remaining" class="wrap-anywhere text-amount" />
        <UiStatus v-if="day && row.side.is_overdue" kind="attention" data-testid="late">{{ day }}</UiStatus>
        <span v-else-if="day" class="text-caption text-muted">{{ day }}</span>
      </div>
    </template>
  </UiListRow>
</template>
