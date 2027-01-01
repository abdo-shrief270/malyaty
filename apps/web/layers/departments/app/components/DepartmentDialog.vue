<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Department, DepartmentInput } from '../types/departments'

// Adds a department, or changes one (`department`): its name and what it is a part of. There are two levels. Emits as <BranchDialog>.
const open = defineModel<boolean>('open', { default: false })
const props = withDefaults(defineProps<{ department?: Department | null; departments: Department[] }>(), { department: null })
const emit = defineEmits<{ saved: [department: Department]; archive: []; remove: []; behind: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const toasts = useToasts()
const form = useFormSubmit()
const stillHere = useStillHere()
const id = useId()

const fieldsOf = (one: Department | null) => ({ name: one?.name ?? '', parent: one?.parent_id ?? '' })
const draft = reactive(fieldsOf(null))
const filled = shallowRef(fieldsOf(null))
const checked = ref(false)
/** A new one got no answer: it may be there. */
const isUnsure = ref(false)
watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    filled.value = fieldsOf(props.department)
    Object.assign(draft, filled.value)
    checked.value = isUnsure.value = false
    form.clear()
  },
  { immediate: true },
)
const hasParts = computed(() => !!props.department && props.departments.some((one) => one.parent_id === props.department!.id))
/** An archived one takes nothing new, but may be where this one is. */
const parents = computed(() => props.departments.filter((one) => !one.parent_id && one.id !== props.department?.id && (!one.is_archived || one.id === filled.value.parent)).map(({ id: value, name: label }) => ({ value, label })))

const input = (of: typeof draft): DepartmentInput => ({ name: of.name.trim(), parent_id: of.parent || null })
const isDirty = computed(() => open.value && Object.keys(changedFields({ ...draft }, filled.value)).length > 0)
const guard = useUnsavedGuard(() => isDirty.value)
const nameProblem = computed(() => (checked.value && !draft.name.trim() ? t('departments.form.missing_name') : form.fieldError('name')))
const otherError = computed(() => (nameProblem.value || form.fieldError('parent_id') ? null : form.error.value))

function doubt(cause: unknown): never {
  isUnsure.value = isAnswerLost(cause)
  throw cause
}
async function send(): Promise<Department> {
  const one = props.department
  if (!one) return (await api.post<ApiData<Department>>('/departments', input(draft)).catch(doubt)).data
  const changes = changedFields(input(draft), input(filled.value))
  return Object.keys(changes).length ? (await api.patch<ApiData<Department>>(`/departments/${one.id}`, changes)).data : one
}
const element = useTemplateRef<HTMLFormElement>('element')
async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  isUnsure.value = false
  if (draft.name.trim()) {
    const { ok, value } = await form.run(send)
    if (!stillHere()) return
    if (ok) {
      filled.value = { ...draft }
      open.value = false
      toasts.success(t(props.department ? 'common.saved' : 'departments.form.added', { name: value.name }))
      return emit('saved', value)
    }
    emit('behind')
  }
  await nextTick()
  element.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
}
function leaveFor(what: 'archive' | 'remove'): void {
  guard.attempt(() => {
    open.value = false
    if (what === 'archive') emit('archive')
    else emit('remove')
  })
}
</script>

<template>
  <GuardedDialog v-model:open="open" :title="department ? department.name : t('departments.add')" :guard="guard" :dirty="isDirty" :pending="form.pending.value">
    <form :id="id" ref="element" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="department-form" @submit.prevent="save">
      <UiInput v-model="draft.name" name="name" required autocomplete="off" :maxlength="150" :label="t('departments.form.name')" :error="nameProblem" />
      <UiSelect v-if="hasParts || parents.length" v-model="draft.parent" name="parent" :label="t('departments.form.parent')" :options="parents" :placeholder="t('departments.form.no_parent')" :disabled="hasParts" :hint="hasParts ? t('departments.form.has_parts') : undefined" :error="form.fieldError('parent_id')" />
      <UiNotice v-if="isUnsure" kind="attention" data-testid="department-unsure">{{ t('departments.form.unsure') }}</UiNotice>
      <UiNotice v-else-if="otherError" kind="danger" data-testid="form-error">{{ otherError }}</UiNotice>
    </form>
    <div v-if="department && ((department.can.archive && !department.is_archived) || department.can.delete)" class="flex flex-wrap gap-2 border-t border-line pt-4">
      <UiButton v-if="department.can.archive && !department.is_archived" variant="secondary" size="sm" :disabled="form.pending.value" data-testid="department-archive" @click="leaveFor('archive')">{{ t('departments.archive.action') }}</UiButton>
      <UiButton v-if="department.can.delete" variant="secondary" size="sm" :disabled="form.pending.value" data-testid="department-delete" @click="leaveFor('remove')">{{ t('common.delete') }}</UiButton>
    </div>
    <template #actions="{ close }">
      <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="department-cancel" @click="close">{{ t('common.cancel') }}</UiButton>
      <UiButton type="submit" size="sm" :form="id" :loading="form.pending.value" data-testid="department-save">{{ t(department ? 'common.save' : 'departments.form.add') }}</UiButton>
    </template>
  </GuardedDialog>
</template>
