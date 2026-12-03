# 12 — Projects and tasks upgrade (Dec 2026)

## Why
- Saving an estimate (or anything else on a task) as System Admin gave a 500: actions needed an employee id. A huge estimate overflowed the column and also gave a 500. Pressing Escape in the estimate field threw the value away.
- Only project members could be assigned, and only the lead or HR/management could manage a project.
- Time could only be put on a task from My day. Project details could not be edited.

## Rules
- **Who manages a project**: `view_company` holders (management, HR, System Admin), the lead, and members with role `manager`. Everyone else who is a member works on tasks.
- **Who can be assigned**: every active employee. Assigning (or bulk assigning) a non-member adds them to the project as a member, so they can open it.
- **Key**: short code in front of task numbers (BATO-1). 2–10 capital letters or digits, starting with a letter. Suggested from the name; never changes after creation.
- **Limits**: project name 120, task title 200, subtask 200, column 60, label 30, description and comment 20,000 characters, estimate 0–1,000 hours.
- **Timer**: the existing current task. It attributes attendance work time to a task, so it only counts while the person is working, and breaks pause it. Moving a task to a done column stops its timers.
- **Manual time**: for yourself only, 1 minute to 24 hours per entry and at most 24 hours of manual time per day, not in the future. Counts in project and task totals. It never changes attendance, overtime, payroll or contractor claims (`TrackedTime` reads timer entries only). The owner edits or deletes their entry; project managers may delete it.
- **Delete a task**: project managers or the reporter, only when no time is recorded on it.
- **Actor null** means System Admin (no employee record). UI shows "System Admin". This login cannot track time.
- **Delete a column**: its tasks move to the chosen column. A project keeps at least one open and one done column.

## Routes (all `work.*`, `keep = preserveScroll + preserveState`)
| name | method, url | body |
|---|---|---|
| projects.store | POST /projects | name, key, description?, billing_type, client_id?, lead_employee_id, due_on?, member_ids?[], manager_ids?[] |
| projects.update | PATCH /projects/{key} | any of name, description, status, lead_employee_id, billing_type, client_id, start_on, due_on |
| projects.members.add | POST /projects/{key}/members | employee_id, role? |
| projects.members.update | PATCH /projects/{key}/members/{employeeId} | role: manager or member |
| projects.members.remove | DELETE same | |
| projects.columns.add / reorder | as before | |
| columns.update | PATCH /columns/{column} | name?, is_done? |
| columns.destroy | DELETE /columns/{column} | move_to (column id) |
| projects.labels.store | POST /projects/{key}/labels | name, color |
| labels.destroy | DELETE /labels/{label} | project labels only |
| projects.tasks.bulk | POST /projects/{key}/tasks/bulk | ids[], and any of column_id, assignee_id, priority, due_on |
| overview | GET /projects/{key}/overview | |
| tasks.store | POST /tasks | project_id, title, body_md?, column_id?, priority?, assignee_id?, estimate_minutes?, due_on?, label_ids?[], stay? (true: return to the page without opening the drawer) |
| tasks.destroy | DELETE /tasks/{task} | redirects to the same page without ?task |
| tasks.time.store | POST /tasks/{task}/time | minutes, spent_on (Y-m-d), note? |
| time.update / time.destroy | PATCH, DELETE /time/{entry} | minutes, spent_on, note |
| tasks.attachments | POST /tasks/{task}/attachments | file |
| attachments.destroy | DELETE /attachments/{attachment} | |
| subtasks.update / destroy | PATCH, DELETE /subtasks/{subtask} | title |
| comments.update / destroy | PATCH, DELETE /comments/{comment} | body |
| timer | POST `attendance.current-task` | task_id (null stops) |

## Props
Types live in `resources/js/types/index.ts` and `resources/js/pages/Work/shared.tsx` (`ProjectScreenProps`, `DrawerTask`, `TaskRow`, `OverviewProps`, `ProjectsProps`, `MyTasksProps`). Board, list and overview share `ProjectScreenProps`.
