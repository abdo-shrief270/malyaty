# Feedback

What people tell us from inside the app: a problem, an idea or something else. Others vote for ideas, and the panel reads, sorts
and answers. A platform module: a message belongs to a person and not to a workspace. Contract:
`/packages/contracts/openapi/feedback.yaml`.

- Nothing of one person is shown to another until an admin makes it public, and only ideas can be (a check in the database).
  Then others see what is in `IdeaResource`: no name, no answer. Those who add a field there, think of this first.
- `admin_note` is in the answers of the panel only.
- `page` goes through `Support\AppPage`: the name of a page, without ids, queries and the tokens of links.
- An answer is mailed after the commit (`Notifications\FeedbackAnswered`). When the mail leaves it is looked at again: is the
  person still there, did they confirm this address, and is this still the answer? `answer_emailed` says whether it was mailed; the
  same answer again goes out only when it was not.
- What waits for an admin (`FeedbackItem::waiting()`) is `new` and never answered. An answer does not change the status.
- `AccountData` takes a person's messages and votes into their copy, and removes them with the account. A public idea stays,
  without a person, a workspace, an answer or a note.
