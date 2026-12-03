import { router } from '@inertiajs/react'
import { Plus, Settings2 } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { PageHeader } from '../../components/shared/PageHeader'
import { StatusBadge } from '../../components/shared/StatusBadge'
import { Button, Tabs, TabsList, TabsTrigger } from '../../components/ui'
import { useShared } from '../../inertia/props'
import { formatDate } from '../../lib/format'
import { NewTaskDialog } from './NewTaskDialog'
import { filterQuery } from './project/filters'
import { ProjectSettingsSheet } from './ProjectSettingsSheet'
import { AvatarStack, type ProjectScreenProps } from './shared'

type View = 'overview' | 'board' | 'list'

export function ProjectHeader({ view, extra }: { view: View; extra?: ReactNode }) {
  const { project, members, can_write } = useShared<ProjectScreenProps>()
  const [adding, setAdding] = useState(false)
  const [settings, setSettings] = useState(false)
  const details = [project.key, project.client_name, project.due_on ? `Due ${formatDate(project.due_on)}` : null].filter(Boolean).join(' · ')

  const go = (v: string) => {
    if (v === 'overview') return router.get(route('work.overview', project.key))
    // Board and list share the same filters, so they travel with the tab switch.
    router.get(route(v === 'board' ? 'work.board' : 'work.list', project.key), filterQuery())
  }

  return (
    <>
      <PageHeader
        title={project.name}
        description={details}
        breadcrumb={[{ label: 'Projects', to: route('work.projects', undefined, false) }, { label: project.key }]}
        actions={
          <>
            {project.status !== 'active' && <StatusBadge status={project.status} />}
            <AvatarStack ids={members.map((m) => m.employee_id)} max={5} />
            {extra}
            <Button icon={<Settings2 size={16} />} onClick={() => setSettings(true)}>
              Project settings
            </Button>
            {can_write && (
              <Button variant="primary" icon={<Plus size={16} />} onClick={() => setAdding(true)}>
                Add task
              </Button>
            )}
          </>
        }
        tabs={
          <Tabs value={view} onValueChange={go}>
            <TabsList>
              <TabsTrigger value="overview">Overview</TabsTrigger>
              <TabsTrigger value="board">Board</TabsTrigger>
              <TabsTrigger value="list">List</TabsTrigger>
            </TabsList>
          </Tabs>
        }
      />
      {adding && <NewTaskDialog onClose={() => setAdding(false)} />}
      <ProjectSettingsSheet open={settings} onOpenChange={setSettings} />
    </>
  )
}
