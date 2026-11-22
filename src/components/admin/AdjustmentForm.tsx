import { useMemo, useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { ChevronDown, Search } from 'lucide-react'
import { adjustmentSchema, type AdjustmentFormInput, type AdjustmentFormValues } from '../../lib/procurementSchemas'
import { useApplyInventoryAdjustment, useUpdateInventoryAdjustment } from '../../hooks/useInventoryAdjustments'
import { useInventory } from '../../hooks/useInventory'
import { useLocations } from '../../hooks/useLocations'
import type { InventoryAdjustment } from '../../types/procurement'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'

export default function AdjustmentForm({
  onClose,
  adjustment,
}: {
  onClose: () => void
  adjustment?: InventoryAdjustment
}) {
  const applyAdjustment = useApplyInventoryAdjustment()
  const updateAdjustment = useUpdateInventoryAdjustment()
  const { data: items, isLoading: isLoadingItems, error: itemsError } = useInventory()
  const { data: locations } = useLocations()
  const [itemPickerOpen, setItemPickerOpen] = useState(false)
  const [itemSearch, setItemSearch] = useState('')

  const {
    register,
    control,
    handleSubmit,
    setValue,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<AdjustmentFormInput, unknown, AdjustmentFormValues>({
    resolver: zodResolver(adjustmentSchema),
    defaultValues: {
      sku: adjustment?.sku ?? '',
      location_id: adjustment?.location_id ?? '',
      quantity_delta: adjustment?.quantity_delta ?? 0,
      reason: adjustment?.reason ?? 'manual_add',
      notes: adjustment?.notes ?? '',
    },
  })

  const reason = useWatch({ control, name: 'reason' })
  const locationId = useWatch({ control, name: 'location_id' })
  const sku = useWatch({ control, name: 'sku' })
  const selectedItem = items?.find((item) => item.sku === sku)
  const filteredItems = useMemo(() => {
    const words = itemSearch.toLowerCase().split(/\s+/).filter(Boolean)
    if (words.length === 0) return items ?? []
    return (items ?? []).filter((item) => {
      const searchableText = `${item.name} ${item.sku}`.toLowerCase()
      return words.every((word) => searchableText.includes(word))
    })
  }, [items, itemSearch])
  const isYardItem = selectedItem?.unit_of_measure === 'yard'
  const isPending = isSubmitting || applyAdjustment.isPending || updateAdjustment.isPending

  async function onSubmit(values: AdjustmentFormValues) {
    if (!selectedItem) {
      setError('sku', { type: 'validate', message: 'Select an item from inventory' })
      return
    }

    const input = {
      inventory_item_id: null,
      sku: values.sku,
      location_id: values.location_id,
      quantity_delta: values.quantity_delta,
      reason: values.reason,
      notes: values.notes,
    }

    if (adjustment) {
      await updateAdjustment.mutateAsync({ id: adjustment.id, ...input })
    } else {
      await applyAdjustment.mutateAsync(input)
    }
    onClose()
  }

  return (
    <form onSubmit={handleSubmit(onSubmit)} className="space-y-4">
      <div>
        <Label className="mb-1 block">Inventory Item</Label>
        <Popover
          open={itemPickerOpen}
          onOpenChange={(open) => {
            setItemPickerOpen(open)
            if (!open) setItemSearch('')
          }}
        >
          <PopoverTrigger
            type="button"
            className="flex h-8 w-full items-center justify-between gap-1.5 rounded-lg border border-input bg-transparent py-2 pr-2 pl-2.5 text-left text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
          >
            <span className={`line-clamp-1 flex-1 ${selectedItem ? '' : 'text-muted-foreground'}`}>
              {selectedItem
                ? `${selectedItem.name} (${selectedItem.sku})`
                : sku
                  ? `SKU ${sku} is not in inventory`
                  : isLoadingItems
                    ? 'Loading inventory items...'
                    : 'Search by item name or SKU'}
            </span>
            <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
          </PopoverTrigger>
          <PopoverContent align="start" className="w-(--anchor-width) gap-1.5 p-1.5">
            <div className="relative">
              <Search className="pointer-events-none absolute top-1/2 left-2 size-4 -translate-y-1/2 text-muted-foreground" />
              <Input
                autoFocus
                value={itemSearch}
                onChange={(event) => setItemSearch(event.target.value)}
                placeholder="Search name or SKU..."
                className="pl-8"
              />
            </div>
            <div className="max-h-64 overflow-y-auto">
              {filteredItems.length === 0 ? (
                <p className="px-2 py-3 text-center text-sm text-muted-foreground">
                  {itemsError
                    ? 'Could not load inventory items'
                    : isLoadingItems
                      ? 'Loading inventory items...'
                      : items?.length
                        ? 'No matching inventory items'
                        : 'No inventory items available'}
                </p>
              ) : (
                filteredItems.map((item) => (
                  <button
                    key={item.id}
                    type="button"
                    onClick={() => {
                      setValue('sku', item.sku, { shouldValidate: true })
                      setItemPickerOpen(false)
                      setItemSearch('')
                    }}
                    className="flex w-full items-center rounded-md px-2 py-1.5 text-left text-sm hover:bg-accent hover:text-accent-foreground"
                  >
                    {item.name} ({item.sku}) — {item.quantity} on hand
                  </button>
                ))
              )}
            </div>
          </PopoverContent>
        </Popover>
        <input type="hidden" {...register('sku')} />
        {selectedItem && (
          <p className="mt-1 text-xs text-muted-foreground">SKU: {selectedItem.sku}</p>
        )}
        {errors.sku && <p className="text-red-600 text-sm mt-1">{errors.sku.message}</p>}
      </div>

      <div>
      <Label className="mb-1 block">Location</Label>
        <Select
          value={locationId ?? ''}
          onValueChange={(v) => setValue('location_id', v ?? '')}
        >
          <SelectTrigger className="w-full">
            <SelectValue placeholder="Select a location">
              {locationId ? (locations?.find((loc) => loc.id === locationId)?.name ?? locationId) : undefined}
            </SelectValue>
          </SelectTrigger>
          <SelectContent>
            {locations?.map((loc) => (
              <SelectItem key={loc.id} value={loc.id}>
                {loc.name}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        {errors.location_id && <p className="text-red-600 text-sm mt-1">{errors.location_id.message}</p>}
      </div>

      <div>
        <Label htmlFor="quantity_delta" className="mb-1 block">Quantity Change (+/-)</Label>
        <Input
          id="quantity_delta"
          type="number"
          step={isYardItem ? '0.000001' : '1'}
          {...register('quantity_delta', { valueAsNumber: true })}
          placeholder="e.g. 10 or -5"
        />
        {errors.quantity_delta && <p className="text-red-600 text-sm mt-1">{errors.quantity_delta.message}</p>}
      </div>

      <div>
        <Label className="mb-1 block">Reason</Label>
        <Select value={reason} onValueChange={(v) => setValue('reason', v as AdjustmentFormValues['reason'])}>
          <SelectTrigger className="w-full">
            <SelectValue>
              {reason === 'manual_add' ? 'Manual Add' :
               reason === 'manual_remove' ? 'Manual Remove' :
               reason === 'cycle_count' ? 'Cycle Count' :
               reason === 'write_off' ? 'Write Off' :
               reason === 'other' ? 'Other' : undefined}
            </SelectValue>
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="manual_add">Manual Add</SelectItem>
            <SelectItem value="manual_remove">Manual Remove</SelectItem>
            <SelectItem value="cycle_count">Cycle Count</SelectItem>
            <SelectItem value="write_off">Write Off</SelectItem>
            <SelectItem value="other">Other</SelectItem>
          </SelectContent>
        </Select>
        {errors.reason && <p className="text-red-600 text-sm mt-1">{errors.reason.message}</p>}
      </div>

      <div>
        <Label htmlFor="notes" className="mb-1 block">Notes (optional)</Label>
        <Input id="notes" {...register('notes')} placeholder="Reason for adjustment" />
      </div>

      <div className="flex justify-end gap-3 pt-2">
        <Button type="button" variant="outline" onClick={onClose}>
          Cancel
        </Button>
        <Button type="submit" disabled={isPending}>
          {isPending ? (adjustment ? 'Saving...' : 'Applying...') : (adjustment ? 'Save Changes' : 'Apply Adjustment')}
        </Button>
      </div>
    </form>
  )
}
