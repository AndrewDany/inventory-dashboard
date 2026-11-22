import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { returnSchema, type ReturnFormInput, type ReturnFormValues } from '../../lib/returnSchema'
import { useCreateReturn, useUpdateReturn } from '../../hooks/useReturns'
import { useLocations } from '../../hooks/useLocations'
import { useSuppliers } from '../../hooks/useSuppliers'
import { useInventory } from '../../hooks/useInventory'
import {
  RETURN_TYPE_LABELS,
  RESOLUTION_LABELS,
  RESOLUTION_OPTIONS_BY_TYPE,
  RESOLUTION_OPTION_DESCRIPTIONS,
  REASON_LABELS,
} from '../../types/returns'
import type { ReturnRecord } from '../../types/returns'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'

export default function ReturnForm({
  onClose,
  returnRecord,
}: {
  onClose: () => void
  returnRecord?: ReturnRecord
}) {
  const { data: locations } = useLocations()
  const { data: suppliers } = useSuppliers()
  const { data: inventoryItems = [] } = useInventory()
  const createReturn = useCreateReturn()
  const updateReturn = useUpdateReturn()

  const {
    register,
    control,
    getValues,
    handleSubmit,
    setValue,
    formState: { errors, isSubmitting },
  } = useForm<ReturnFormInput, unknown, ReturnFormValues>({
    resolver: zodResolver(returnSchema),
    defaultValues: returnRecord
      ? {
          return_type: returnRecord.return_type,
          sku: returnRecord.sku,
          replacement_sku: returnRecord.replacement_sku ?? returnRecord.sku,
          inventory_item_id: returnRecord.inventory_item_id ?? undefined,
          location_id: returnRecord.location_id,
          quantity: returnRecord.quantity,
          unit_cost: returnRecord.unit_cost ?? undefined,
          refund_amount: returnRecord.refund_amount ?? undefined,
          reason: returnRecord.reason,
          resolution: returnRecord.resolution,
          supplier_id: returnRecord.supplier_id ?? undefined,
          customer_name: returnRecord.customer_name ?? undefined,
          notes: returnRecord.notes ?? undefined,
        }
      : { return_type: 'customer_return', reason: 'damaged', replacement_sku: '' },
  })

  const returnType = useWatch({ control, name: 'return_type' })
  const locationId = useWatch({ control, name: 'location_id' })
  const supplierId = useWatch({ control, name: 'supplier_id' })
  const resolution = useWatch({ control, name: 'resolution' })
  const reason = useWatch({ control, name: 'reason' })
  const inventoryItemId = useWatch({ control, name: 'inventory_item_id' })
  const replacementSku = useWatch({ control, name: 'replacement_sku' })

  const resolutionOptions = RESOLUTION_OPTIONS_BY_TYPE[returnType]

  // Resolving the picked item to both `sku` and `inventory_item_id` (rather
  // than leaving SKU as free text) is what lets process_return() find the
  // row to restock — a return submitted with inventory_item_id left null
  // gets logged and marked completed, but silently never touches
  // inventory_items.quantity.
  function handlePickInventoryItem(inventoryItemIdValue: string) {
    const item = inventoryItems.find((i) => String(i.id) === inventoryItemIdValue)
    if (!item) return
    setValue('inventory_item_id', item.id)
    setValue('sku', item.sku)
    if (!getValues('replacement_sku')) {
      setValue('replacement_sku', item.sku)
    }
    if (item.unit_price != null) {
      setValue('unit_cost', item.unit_price)
    }
    if (!locationId && item.location_id) {
      setValue('location_id', item.location_id)
    }
  }

  async function onSubmit(values: ReturnFormValues) {
    if (returnRecord) {
      await updateReturn.mutateAsync({ returnId: returnRecord.id, values })
    } else {
      await createReturn.mutateAsync(values)
    }
    onClose()
  }

  return (
    <form onSubmit={handleSubmit(onSubmit)} className="space-y-4">
      {returnRecord?.status === 'completed' && (
        <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
          This return is completed. If your changes affect stock, inventory and stock history will be updated.
        </p>
      )}
      <div>
        <Label className="mb-1 block">Return Type</Label>
        <Select
          value={returnType}
          onValueChange={(v) => {
            setValue('return_type', v as ReturnFormValues['return_type'])
            setValue('resolution', RESOLUTION_OPTIONS_BY_TYPE[v as ReturnFormValues['return_type']][0].value)
          }}
        >
          <SelectTrigger className="w-full">
            <SelectValue>
              {returnType ? RETURN_TYPE_LABELS[returnType] : undefined}
            </SelectValue>
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="customer_return">Customer Return</SelectItem>
            <SelectItem value="damaged_stock">Damaged Stock (found in your inventory)</SelectItem>
            <SelectItem value="supplier_return">Supplier Return (sending back for credit)</SelectItem>
          </SelectContent>
        </Select>
      </div>

      <div>
        <Label className="mb-1 block">Returned Item</Label>
        <Select
          value={inventoryItemId != null ? String(inventoryItemId) : ''}
          onValueChange={(v) => handlePickInventoryItem(v as string)}
        >
          <SelectTrigger className="w-full">
            <SelectValue placeholder="Pick an existing item">
              {(value: string) => {
                const picked = inventoryItems.find((i) => String(i.id) === value)
                return picked ? `${picked.name} (${picked.sku}) — ${picked.quantity} on hand` : undefined
              }}
            </SelectValue>
          </SelectTrigger>
          <SelectContent>
            {inventoryItems.map((item) => (
              <SelectItem key={item.id} value={String(item.id)}>
                {item.name} ({item.sku}) — {item.quantity} on hand
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        {errors.sku && <p className="text-red-600 text-sm mt-1">{errors.sku.message}</p>}
        {errors.inventory_item_id && (
          <p className="text-red-600 text-sm mt-1">{errors.inventory_item_id.message}</p>
        )}
        {/* Hidden field keeps `sku` registered with react-hook-form; it's populated by handlePickInventoryItem above. */}
        <input type="hidden" {...register('sku')} />
      </div>

      {returnType === 'customer_return' && resolution === 'replace' && (
        <div>
          <Label className="mb-1 block">Replacement Item</Label>
          <Select
            value={replacementSku ?? ''}
            onValueChange={(value) => setValue('replacement_sku', value ?? '')}
          >
            <SelectTrigger className="w-full">
              <SelectValue placeholder="Pick the item given to the customer">
                {replacementSku
                  ? (() => {
                      const item = inventoryItems.find((candidate) => candidate.sku === replacementSku)
                      return item ? `${item.name} (${item.sku}) — ${item.quantity} on hand` : replacementSku
                    })()
                  : undefined}
              </SelectValue>
            </SelectTrigger>
            <SelectContent>
              {inventoryItems.map((item) => (
                <SelectItem key={item.id} value={item.sku}>
                  {item.name} ({item.sku}) — {item.quantity} on hand
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          {errors.replacement_sku && (
            <p className="text-red-600 text-sm mt-1">{errors.replacement_sku.message}</p>
          )}
        </div>
      )}

      <div className="grid grid-cols-2 gap-4">
        <div>
          <Label htmlFor="quantity" className="mb-1 block">Quantity</Label>
          <Input id="quantity" type="number" step="0.01" {...register('quantity')} />
          {errors.quantity && <p className="text-red-600 text-sm mt-1">{errors.quantity.message}</p>}
        </div>
        <div>
          <Label htmlFor="unit_cost" className="mb-1 block">Unit Cost (optional)</Label>
          <Input id="unit_cost" type="number" step="0.01" {...register('unit_cost')} />
        </div>
      </div>

      {resolution === 'refund' && (
        <div>
          <Label htmlFor="refund_amount" className="mb-1 block">Refund Amount (GHC)</Label>
          <Input id="refund_amount" type="number" step="0.01" {...register('refund_amount')} />
          {errors.refund_amount && (
            <p className="text-red-600 text-sm mt-1">{errors.refund_amount.message}</p>
          )}
          <p className="mt-1 text-xs text-slate-500">
            This amount is deducted from revenue for the month the return is processed.
          </p>
        </div>
      )}

      <div>
        <Label className="mb-1 block">Location</Label>
        <Select value={locationId ?? ''} onValueChange={(v) => setValue('location_id', v ?? '')}>
          <SelectTrigger className="w-full">
            <SelectValue placeholder="Select a location">
              {locationId
                ? (locations?.find((loc) => loc.id === locationId)?.name ?? locationId)
                : undefined}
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
        <Label className="mb-1 block">Reason</Label>
        <Select value={reason} onValueChange={(v) => setValue('reason', v as ReturnFormValues['reason'])}>
          <SelectTrigger className="w-full">
            <SelectValue>
              {reason ? REASON_LABELS[reason] : undefined}
            </SelectValue>
          </SelectTrigger>
          <SelectContent>
            {Object.entries(REASON_LABELS).map(([value, label]) => (
              <SelectItem key={value} value={value}>
                {label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>

      <div>
        <Label className="mb-1 block">Resolution</Label>
        <Select value={resolution} onValueChange={(v) => setValue('resolution', v as ReturnFormValues['resolution'])}>
          <SelectTrigger className="w-full">
            <SelectValue>
              {resolution ? RESOLUTION_LABELS[resolution] : undefined}
            </SelectValue>
          </SelectTrigger>
          <SelectContent>
            {resolutionOptions.map((opt) => (
              <SelectItem key={opt.value} value={opt.value}>
                {opt.label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        {resolution && (
          <p className="mt-1.5 rounded-lg bg-indigo-50 px-3 py-2 text-xs text-indigo-700">
            {RESOLUTION_OPTION_DESCRIPTIONS[resolution]}
          </p>
        )}
      </div>

      {returnType === 'customer_return' && (
        <div>
          <Label htmlFor="customer_name" className="mb-1 block">Customer Name</Label>
          <Input id="customer_name" placeholder="e.g. Jane Doe" {...register('customer_name')} />
          {errors.customer_name && <p className="text-red-600 text-sm mt-1">{errors.customer_name.message}</p>}
        </div>
      )}

      {returnType === 'supplier_return' && (
        <div>
          <Label className="mb-1 block">Supplier</Label>
          <Select value={supplierId ?? ''} onValueChange={(v) => setValue('supplier_id', v ?? '')}>
            <SelectTrigger className="w-full">
              <SelectValue placeholder="Select a supplier">
                {supplierId ? (suppliers?.find((s) => s.id === supplierId)?.name ?? supplierId) : undefined}
              </SelectValue>
            </SelectTrigger>
            <SelectContent>
              {suppliers?.map((s) => (
                <SelectItem key={s.id} value={s.id}>
                  {s.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          {errors.supplier_id && <p className="text-red-600 text-sm mt-1">{errors.supplier_id.message}</p>}
        </div>
      )}

      <div>
        <Label htmlFor="notes" className="mb-1 block">Notes</Label>
        <Input id="notes" {...register('notes')} />
      </div>

      <div className="flex justify-end gap-3 pt-2">
        <Button type="button" variant="outline" onClick={onClose}>
          Cancel
        </Button>
        <Button type="submit" disabled={isSubmitting}>
          {isSubmitting ? (returnRecord ? 'Saving...' : 'Logging...') : (returnRecord ? 'Save Changes' : 'Log Return')}
        </Button>
      </div>
    </form>
  )
}