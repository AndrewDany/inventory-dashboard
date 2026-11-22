import { useState, type FormEvent } from 'react'
import { useSettings, useUpdateSetting } from '../../hooks/useSettings'
import { Button } from '@/components/ui/button'

export default function SettingsForm() {
  const { data: settings, isLoading } = useSettings()
  const updateSetting = useUpdateSetting()

  const [companyName, setCompanyName] = useState<string | null>(null)
  const [reorderLevel, setReorderLevel] = useState<string | null>(null)
  const companyNameValue = companyName ?? settings?.company_name ?? ''
  const reorderLevelValue = reorderLevel ?? settings?.default_reorder_level ?? ''

  async function handleSubmit(e: FormEvent) {
    e.preventDefault()
    await updateSetting.mutateAsync({ key: 'company_name', value: companyNameValue })
    await updateSetting.mutateAsync({ key: 'default_reorder_level', value: reorderLevelValue })
  }

  if (isLoading) return <p className="text-gray-500 text-sm">Loading settings...</p>

  return (
    <form onSubmit={handleSubmit} className="space-y-4">
      <div>
        <label className="block text-sm font-medium text-gray-700 mb-1">Company Name</label>
        <input
          type="text"
          value={companyNameValue}
          onChange={(e) => setCompanyName(e.target.value)}
          className="w-full border border-gray-300 rounded px-3 py-2"
        />
      </div>

      <div>
        <label className="block text-sm font-medium text-gray-700 mb-1">
          Default Reorder Level (used for new items)
        </label>
        <input
          type="number"
          value={reorderLevelValue}
          onChange={(e) => setReorderLevel(e.target.value)}
          className="w-full border border-gray-300 rounded px-3 py-2"
        />
      </div>

      <Button type="submit" disabled={updateSetting.isPending}>
        {updateSetting.isPending ? 'Saving...' : 'Save Settings'}
      </Button>
    </form>
  )
}