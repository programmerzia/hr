import { useId, type ReactNode } from 'react'
import { Label } from '../../../components/ui'
import { cn } from '../../../lib/cn'
import type { Label as TaskLabel } from '../../../types'

const dots: Record<TaskLabel['color'], string> = {
  neutral: 'bg-fg-subtle',
  success: 'bg-chart-6',
  warning: 'bg-chart-4',
  danger: 'bg-chart-5',
  info: 'bg-chart-2',
  accent: 'bg-chart-1',
}

export const labelColors: { value: TaskLabel['color']; label: string }[] = [
  { value: 'neutral', label: 'Grey' },
  { value: 'accent', label: 'Indigo' },
  { value: 'info', label: 'Blue' },
  { value: 'success', label: 'Green' },
  { value: 'warning', label: 'Amber' },
  { value: 'danger', label: 'Red' },
]

export function ColorDot({ color, className }: { color: TaskLabel['color']; className?: string }) {
  return <span className={cn('inline-block size-2 shrink-0 rounded-full', dots[color], className)} aria-hidden />
}

/** Small "18/120" counter; turns red at the limit. */
export function CharCount({ value, max }: { value: string; max: number }) {
  return (
    <span className={cn('num text-xs', value.length >= max ? 'text-danger' : 'text-fg-subtle')} aria-hidden>
      {value.length}/{max}
    </span>
  )
}

/** Field with a live character counter next to the label. The child must be a single input or textarea. */
export function CountedField({
  label,
  value,
  max,
  hint,
  error,
  required,
  className,
  children,
}: {
  label: string
  value: string
  max: number
  hint?: string
  error?: string
  required?: boolean
  className?: string
  children: (props: { id: string; 'aria-describedby'?: string; 'aria-invalid'?: boolean }) => ReactNode
}) {
  const id = useId()
  const desc = error || hint ? `${id}-desc` : undefined
  return (
    <div className={cn('flex flex-col gap-1.5', className)}>
      <div className="flex items-baseline justify-between gap-2">
        <Label htmlFor={id}>
          {label}
          {required && <span className="text-danger"> *</span>}
        </Label>
        <CharCount value={value} max={max} />
      </div>
      {children({ id, 'aria-describedby': desc, 'aria-invalid': error ? true : undefined })}
      {(error || hint) && (
        <p id={desc} className={cn('text-xs', error ? 'text-danger' : 'text-fg-muted')}>
          {error ?? hint}
        </p>
      )}
    </div>
  )
}

/** First server error whose key is `field` or starts with `field.` (array fields such as member_ids.0). */
export function errorFor(errors: Record<string, string | undefined>, ...fields: string[]): string | undefined {
  for (const f of fields) {
    const k = Object.keys(errors).find((e) => e === f || e.startsWith(`${f}.`))
    if (k && errors[k]) return errors[k]
  }
  return undefined
}
