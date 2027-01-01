import { MessageSquare, Sparkles } from '@lucide/vue'
import type { Component } from 'vue'
import type { ClaudeNow, FeedbackSummary } from '#layers/admin/app/types/overview'
import type { useLoad } from '~/composables/useLoad'

/** One line of "Needs you" on the overview. */
export interface AttentionItem {
  key: string
  icon: Component
  title: string
  caption?: string
  /** With its language prefix; null when there is no page to go to. */
  to: string | null
}

/** Something that may need the admin. `items` is read once the answer is there, and may be empty. */
export interface AttentionSource {
  key: string
  /** What it is called when it could not be asked. */
  name: string
  load: Pick<ReturnType<typeof useLoad<unknown>>, 'error' | 'pending' | 'reload'>
  items: () => AttentionItem[]
}

type Loaded<T> = Pick<ReturnType<typeof useLoad<T>>, 'data' | 'error' | 'pending' | 'reload'>

/** From this much of its monthly limit on, Claude needs a look; the API writes its email at the same point. */
const CLAUDE_NEAR_LIMIT = 0.8

/**
 * The sources of "Needs you". Each turns one answer into lines and stands for itself, so one that fails takes no other
 * with it. To add one: a function here, its texts under `admin.attention`, and one entry in `attention` of the overview
 * page (failed background tasks and workspaces close to a limit are to come).
 */
export function useAttention() {
  const { t } = useI18n()
  const labels = useAdminLabels()
  const { linkTo } = useAdminSections()

  function messages(load: Loaded<FeedbackSummary>): AttentionSource {
    return {
      key: 'feedback',
      name: t('admin.nav.feedback'),
      load,
      items: () => {
        const { counts, newest_new: newest } = load.data.value ?? {}
        if (!counts?.new) return []
        const caption = newest ? t(`admin.attention.newest_${newest.kind}`, { title: isolate(newest.title) }) : undefined
        return [{ key: 'feedback', icon: MessageSquare, title: labels.plural('admin.attention.messages', counts.new), caption, to: linkTo('feedback') }]
      },
    }
  }

  function claude(load: Loaded<ClaudeNow>): AttentionSource {
    const line = (title: string, caption: string): AttentionItem[] => [{ key: 'ai', icon: Sparkles, title, caption, to: linkTo('ai') }]
    return {
      key: 'ai',
      name: t('admin.nav.ai'),
      load,
      items: () => {
        if (!load.data.value) return []
        const { settings, total } = load.data.value
        if (!settings.is_enabled) return line(t('admin.attention.claude_off'), t('admin.attention.claude_off_text'))
        const limit = settings.monthly_limit_micros
        const used = limit ? total.cost_micros / limit : 0
        if (settings.is_paused || used >= 1) return line(t('admin.attention.claude_limit'), t('admin.attention.claude_limit_text'))
        // Never "100%" before it is.
        return used >= CLAUDE_NEAR_LIMIT ? line(t('admin.attention.claude_near', { percent: labels.percent(Math.floor(used * 100)) }), t('admin.attention.claude_near_text')) : []
      },
    }
  }

  return { messages, claude }
}
