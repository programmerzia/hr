import { useState, type InputHTMLAttributes } from 'react'
import { Field, Input } from '../../../components/ui'
import { revertOnEscape } from './context'

/** null: nothing changed. error: show it and send nothing. draft: sent; show this text. */
export type CommitResult = { error: string } | { draft: string } | null

interface Props extends Omit<InputHTMLAttributes<HTMLInputElement>, 'value' | 'onChange' | 'onBlur' | 'onKeyDown'> {
  value: string
  onCommit: (draft: string) => CommitResult
  /** Error from the server for this field. */
  serverError?: string
  label?: string
  hint?: string
}

/** Text input that saves on Enter or blur, reverts on Escape and shows its own errors. */
export function EditableText({ value, onCommit, serverError, label, hint, className, ...rest }: Props) {
  const [draft, setDraft] = useState(value)
  const [localError, setLocalError] = useState<string | null>(null)
  const [lastSent, setLastSent] = useState<string | null>(null)
  const [seen, setSeen] = useState({ value, serverError })

  // A new saved value or a server error replaces whatever was typed or sent.
  if (seen.value !== value || seen.serverError !== serverError) {
    setSeen({ value, serverError })
    if (seen.value !== value) setDraft(value)
    setLastSent(null)
  }

  const commit = () => {
    if (draft === lastSent) return
    const result = onCommit(draft)
    if (result === null) return setLocalError(null)
    if ('error' in result) return setLocalError(result.error)
    setLocalError(null)
    setDraft(result.draft)
    setLastSent(result.draft)
  }
  const revert = () => {
    setDraft(value)
    setLocalError(null)
    setLastSent(null)
  }
  const error = localError ?? serverError ?? undefined

  const input = (
    <Input
      {...rest}
      ref={revertOnEscape(revert)}
      value={draft}
      onChange={(e) => {
        setDraft(e.target.value)
        setLocalError(null)
      }}
      onBlur={commit}
      onKeyDown={(e) => {
        if (e.key === 'Enter') {
          e.preventDefault()
          commit()
        }
      }}
      aria-invalid={error ? true : undefined}
      className={className}
    />
  )
  if (label) {
    return (
      <Field label={label} hint={hint} error={error}>
        {input}
      </Field>
    )
  }
  return (
    <div className="flex min-w-0 flex-col gap-1">
      {input}
      {error && <p className="text-xs text-danger">{error}</p>}
    </div>
  )
}
