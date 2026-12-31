/// Projects and what stands on them, and the words about work that time and invoices use too.
const projectsEn = <String, String>{
  'nav.projects': 'Projects',

  'work.hours': '{count} h',
  'work.minutes': '{count} min',
  'work.draft_invoice': 'Draft invoice',

  'projects.one': 'Project',
  'projects.picker.title': 'Choose a project',
  'projects.picker.empty': 'There is no project to choose yet.',

  'projects.unsure.new':
      'No answer came back, so the project may have been added. Look in the list before you try again.',
  'projects.unsure.change': 'No answer came back, so your changes may not be saved. Save again to be sure.',
  'projects.unsure.act': 'No answer came back, so it may have been done. Look at it before you try again.',
  'projects.stage.unsure_new':
      'No answer came back, so the stage may have been added. Look at the stages before you try again.',

  'projects.error.in_use': 'There are transactions, amounts owed, invoices or time on this project, so it cannot be deleted. Mark it as done or cancelled instead: its records stay.',
  'projects.error.is_billed':
      'The client was asked for money of this project already, so its client and currency stay as they are.',
  'projects.error.stage_on_invoice':
      'This stage is on a draft invoice, so its amount stays. Take it off the draft first, then change it.',
  'projects.error.stage_is_fixed':
      'The client was asked for this stage already, or it is on an invoice, so it stays as it is.',
  'projects.error.stage_not_planned': 'The client owes this stage already, or it is on an invoice.',
  'projects.error.stage_not_due': 'The client does not owe this stage by itself.',
  'projects.error.stage_has_payments':
      'The client paid a part of this stage already. Take its payments off first, then take it back.',
  'projects.error.in_progress': 'Your first request is still being saved. Wait a moment and look again.',

  'activity.action.project.created': 'Added a project',
  'activity.action.project.updated': 'Changed a project',
  'activity.action.project.deleted': 'Deleted a project',
  'activity.action.milestone.created': 'Added a stage to a project',
  'activity.action.milestone.updated': 'Changed a stage of a project',
  'activity.action.milestone.deleted': 'Deleted a stage of a project',
};
