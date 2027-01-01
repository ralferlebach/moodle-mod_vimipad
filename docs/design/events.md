# Events in the Moodle log

What the plugin writes to the log of the site, what it leaves out, and why. (#45)

## Rules

- An event is written once, after the change has been stored. A step that was refused, failed or
  changed nothing writes none.
- A grade counts as saved when the gradebook of Moodle has it, for everybody it is meant for. If
  that refuses, because the activity or a grade is locked there, the grade is stored here and the
  teacher is told. The event is written, and the activity becomes complete, when saving again
  succeeds. A rubric or marking guide counts as changed if a level, a score or a remark is another
  one, whatever the points are in the end.
- An event names who did it, in which activity, and the id of the object. It never contains what
  somebody wrote: no labels, comments, feedback, prompts or drafts.
- The names are language strings that the interface already uses for the same thing.
- Every way to the same step writes the same event. The page and the web services share it.

## Events

| Step | Event | Object | Reason |
|---|---|---|---|
| Open the activity | `course_module_viewed` | activity | Moodle convention |
| Open the list of activities in a course | `course_module_instance_list_viewed` | – | Moodle convention |
| Change a map, also by import | `map_updated` | map | Who worked on a shared map |
| Hand in, alone or as a group | `snapshot_submitted` | submission | Basis of the assessment |
| Grade | `snapshot_graded` | submission | Basis of the assessment |
| Open a submission again | `submission_reopened` | map | Withdraws a submission |
| Add an annotation | `annotation_created` | annotation | Feedback to a learner |
| Set the reference solution | `reference_set` | submission | Changes how maps are scored |
| Remove the reference solution | `reference_removed` | submission | Changes how maps are scored |
| Draft of the feedback by the AI service | `ai_draft_created` | draft | Data went to an external service |
| Accept a draft | `ai_draft_accepted` | draft | A person took responsibility for the text |
| Assessment by the AI service | `ai_assessment_run` | submission | Data went to an external service |
| Write a journal entry for teachers | `journal_entry_created` | entry | Contribution of a learner |
| Allocate peer reviews | `peer_reviews_allocated` | activity | Work for many learners; the number is included |
| Save a peer review | `peer_review_saved` | review | Contribution of a learner |
| Export a map as JSON or XML | `map_exported` | map | Data leaves the site; the format is included |

`ai_assessment_run` and `map_exported` change nothing. They are logged because data is handed on.

## Left out on purpose

| Step | Reason |
|---|---|
| Private journal entry | Teachers must not learn that there is one, and they can read the log |
| Whose map a peer review is about | Reviews are anonymous |
| Start, agree to or cancel handing in as a group | A step on the way. The group gets a message, and the submission itself is logged |
| Move elements, locks for editing, polling for changes | Technical, and many per minute |
| Read the journal, the history or the report | Covered by `course_module_viewed` |
| Export as an image | Happens in the browser. The server does not hear of it |
| Refused attempts | Moodle reports missing permissions itself |
