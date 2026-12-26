<script setup lang="ts">
import type { ApiData } from '~/types/api'
import type { Contact, ContactInput, ContactRole } from '../types/contacts'

// Add a contact, or change one (`contact`). A change sends only what is different.
//
//   <ContactFormDialog v-model:open="open" name="Mona" role="client" @saved="(contact) => ..." />
//   <ContactFormDialog v-model:open="open" :contact="contact" :reload="refresh" @saved="..." />
//
//   reload    gets the newest version of `contact` into this prop: asked for when a change got no answer or was refused
//   unsure    a new one may have been added without us hearing of it: the lists on screen are behind
const open = defineModel<boolean>('open', { default: false })

const props = withDefaults(defineProps<{ contact?: Contact | null; name?: string; role?: ContactRole; reload?: () => Promise<void> }>(), {
  contact: null,
  name: '',
  role: undefined,
  reload: undefined,
})

const emit = defineEmits<{ saved: [contact: Contact]; unsure: [] }>()

const { t } = useI18n()
const api = useWorkspaceApi()
const toasts = useToasts()
const people = useWorkspacePeople()
const stillHere = useStillHere()
const form = useFormSubmit()
const formId = useId()

const draft = reactive(contactFields(null))
/** What the fields held when they were filled. */
let filled = contactFields(null)
/** No answer came back: the name of a new one, which may be there, or the change of one. */
const unsure = ref<string | null>(null)
const checked = ref(false)
// The fields start afresh each time the form opens.
const opened = ref(0)

watch(
  open,
  (isOpen) => {
    if (!isOpen) return
    form.clear()
    unsure.value = null
    checked.value = false
    filled = { ...contactFields(props.contact), ...(props.contact ? {} : { name: props.name }) }
    if (!props.contact && props.role) filled[`is_${props.role}`] = true
    Object.assign(draft, filled)
    opened.value += 1
    if (!people.data.value) void people.reload()
  },
  { immediate: true },
)
watch(
  () => props.contact,
  (contact) => {
    if (!open.value || !contact) return
    const now = contactFields(contact)
    followRecord(draft, filled, now)
    filled = now
  },
)

const dirty = computed(() => open.value && opened.value > 0 && Object.keys(changedFields({ ...draft }, filled)).length > 0)
const guard = useUnsavedGuard(() => dirty.value)
const close = (): Promise<void> => guard.attempt(() => (open.value = false))

const input = (fields: typeof filled): ContactInput => ({
  ...fields,
  name: fields.name.trim(),
  phone: fields.phone.trim() || null,
  email: fields.email.trim() || null,
  notes: fields.notes.trim() || null,
  linked_user_id: fields.linked_user_id || null,
})
const changes = (contact: Contact): Partial<ContactInput> => changedFields(input({ ...draft }), input(contactFields(contact)))

const roles = contactRoles.map((role) => ({ role, field: `is_${role}` as const }))
const nameError = computed(() => (checked.value && !draft.name.trim() ? t('contacts.form.name_missing') : form.fieldError('name')))
const rolesError = computed(() => (checked.value && !rolesOf(draft).length ? t('contacts.form.role_missing') : roles.map(({ field }) => form.fieldError(field)).find(Boolean)))
const fieldFailed = computed(() => Object.keys(form.fieldErrors.value).length > 0)

// Somebody who works here too. Alone in a workspace there is nobody to choose.
const linkable = computed(() => {
  const list = (people.data.value ?? []).map((person) => ({ value: person.id, label: person.isMe ? t('contacts.linked.me', { name: person.name }) : person.name }))
  // They left the workspace since, or their name is not ours to see.
  if (filled.linked_user_id && !list.some((item) => item.value === filled.linked_user_id)) list.push({ value: filled.linked_user_id, label: t('contacts.linked.unknown') })
  return list
})
const showLinked = computed(() => people.canSee.value && !!people.data.value && (linkable.value.length > 1 || !!filled.linked_user_id))

const element = useTemplateRef<HTMLFormElement>('element')
async function toFirstError(): Promise<void> {
  await nextTick()
  const wrong = element.value?.querySelector<HTMLElement>('[aria-invalid="true"], [data-invalid] input')
  // The button was off while it was sent, and lost the focus.
  if (wrong || isFocusLost()) (wrong ?? document.querySelector<HTMLElement>(`[type="submit"][form="${formId}"]`))?.focus()
}

async function send(): Promise<Contact> {
  const contact = props.contact
  if (!contact) {
    const body = input({ ...draft })
    try {
      return (await api.post<ApiData<Contact>>('/contacts', body)).data
    } catch (cause) {
      if (isAnswerLost(cause) && stillHere()) {
        unsure.value = body.name
        emit('unsure')
      }
      throw cause
    }
  }
  const changed = changes(contact)
  if (!Object.keys(changed).length) return contact
  try {
    return (await api.patch<ApiData<Contact>>(`/contacts/${contact.id}`, changed)).data
  } catch (cause) {
    if (isBehind(cause) && stillHere()) {
      await props.reload?.()
      await nextTick()
      // It was saved after all.
      if (isAnswerLost(cause) && props.contact && !Object.keys(changes(props.contact)).length) return props.contact
    }
    if (isAnswerLost(cause)) unsure.value = contact.name
    throw cause
  }
}

async function save(): Promise<void> {
  if (form.pending.value) return
  checked.value = true
  unsure.value = null
  if (!draft.name.trim() || !rolesOf(draft).length) return toFirstError()
  const { ok, value } = await form.run(send)
  if (!stillHere()) return
  if (!ok) return toFirstError()
  open.value = false
  toasts.success(props.contact ? t('common.saved') : t('contacts.added', { name: isolate(value.name) }))
  emit('saved', value)
}
</script>

<template>
  <div class="contents">
    <!-- With something typed in it, Escape and a click beside it ask first. -->
    <UiDialog
      v-model:open="open"
      :title="contact ? t('contacts.form.edit_title', { name: isolate(contact.name) }) : t('contacts.form.add_title')"
      :locked="form.pending.value || dirty"
      @cancel.self="dirty && !form.pending.value && close()"
      @click.self="dirty && !form.pending.value && close()"
    >
      <form :id="formId" ref="element" :key="opened" class="flex flex-col gap-4" novalidate autocomplete="off" data-testid="contact-form" @submit.prevent="save">
        <UiNotice v-if="unsure" kind="attention" data-testid="contact-unsure">{{ contact ? t('contacts.form.unsure_change') : t('contacts.form.unsure_new', { name: isolate(unsure) }) }}</UiNotice>
        <UiNotice v-else-if="form.error.value && !fieldFailed" kind="danger" data-testid="contact-form-error">{{ form.error.value }}</UiNotice>
        <UiInput v-model="draft.name" :label="t('contacts.form.name')" name="name" required autocomplete="off" :maxlength="150" :error="nameError" />
        <fieldset :data-invalid="rolesError ? '' : undefined" :aria-describedby="rolesError ? `${formId}-roles` : undefined">
          <legend class="text-body font-semibold text-ink">{{ t('contacts.form.roles') }} <span aria-hidden="true" class="text-danger">*</span></legend>
          <div class="grid grid-cols-2 gap-x-4">
            <UiCheckbox v-for="{ role: item, field } in roles" :key="item" v-model="draft[field]" :label="t(`contacts.roles.${item}`)" :name="field" />
          </div>
          <p v-if="rolesError" :id="`${formId}-roles`" role="alert" class="text-caption font-semibold text-danger">{{ rolesError }}</p>
        </fieldset>
        <UiInput v-model="draft.phone" type="tel" inputmode="tel" dir="ltr" :label="t('contacts.form.phone')" name="phone" autocomplete="off" :maxlength="40" :error="form.fieldError('phone')" />
        <UiInput v-model="draft.email" type="email" inputmode="email" dir="ltr" :label="t('contacts.form.email')" name="email" autocomplete="off" :maxlength="254" :error="form.fieldError('email')" />
        <UiSelect
          v-if="showLinked"
          v-model="draft.linked_user_id"
          :label="t('contacts.form.linked')"
          :hint="t('contacts.form.linked_hint')"
          :options="linkable"
          :placeholder="t('contacts.form.not_linked')"
          name="linked_user_id"
          :error="form.fieldError('linked_user_id')"
        />
        <ContactNotesField v-model="draft.notes" :label="t('contacts.form.notes')" :error="form.fieldError('notes')" />
      </form>
      <template #actions>
        <UiButton variant="secondary" size="sm" :disabled="form.pending.value" data-testid="contact-cancel" @click="close">{{ t('common.cancel') }}</UiButton>
        <UiButton type="submit" :form="formId" size="sm" :loading="form.pending.value" data-testid="contact-save">{{ contact ? t('common.save') : t('contacts.form.add') }}</UiButton>
      </template>
    </UiDialog>
    <UnsavedQuestion :guard="guard" />
  </div>
</template>
