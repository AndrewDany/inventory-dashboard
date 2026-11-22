import { useMemo, useState } from 'react'
import { useForm, useFieldArray, useWatch, Controller } from 'react-hook-form'
import { ChevronDown, Search } from 'lucide-react'
import { zodResolver } from '@hookform/resolvers/zod'
import { toast } from 'sonner'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import {
  useCreatePurchaseOrder,
  useUpdatePurchaseOrder,
  type PurchaseOrderWithItems,
} from '../../hooks/usePurchaseOrders'
import { useSuppliers } from '../../hooks/useSuppliers'
import { useInventory } from '../../hooks/useInventory'
import {
  purchaseOrderSchema,
  type PurchaseOrderFormValues,
  type PurchaseOrderFormInput,
} from '../../lib/procurementSchemas'


type PickerItem = {
  id: string | number
  name: string
  sku: string
  unit_of_measure?: 'kg' | 'yard' | null
}

// Searchable item picker: type part of a name or SKU to filter; the list
// shows about 8 rows at a time and scrolls (vertically and horizontally).
function InventoryItemPicker({
  items,
  value,
  onPick,
}: {
  items: PickerItem[]
  value: string
  onPick: (id: string) => void
}) {
  const [open, setOpen] = useState(false)
  const [query, setQuery] = useState('')

  const picked = items.find((i) => String(i.id) === value)
  const filtered = useMemo(() => {
    const words = query.toLowerCase().split(/\s+/).filter(Boolean)
    if (words.length === 0) return items
    return items.filter((i) => {
      const text = `${i.name} ${i.sku} ${i.unit_of_measure ?? ''}`.toLowerCase()
      return words.every((w) => text.includes(w))
    })
  }, [items, query])

  function choose(id: string) {
    onPick(id)
    setOpen(false)
  }

  return (
    <Popover
      open={open}
      onOpenChange={(next) => {
        setOpen(next)
        if (!next) setQuery('')
      }}
    >
      <PopoverTrigger
        type="button"
        className="flex h-8 w-full items-center justify-between gap-1.5 rounded-lg border border-input bg-transparent py-2 pr-2 pl-2.5 text-left text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
      >
        <span className={`line-clamp-1 flex-1 ${picked ? '' : 'text-muted-foreground'}`}>
          {picked ? `${picked.name} (${picked.sku})` : 'Pick an existing item, or enter a new SKU below'}
        </span>
        <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
      </PopoverTrigger>
      <PopoverContent align="start" className="w-(--anchor-width) gap-1.5 p-1.5">
        <div className="relative">
          <Search className="pointer-events-none absolute top-1/2 left-2 size-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            autoFocus
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault()
                if (filtered[0]) choose(String(filtered[0].id))
              }
            }}
            placeholder="Search name or SKU..."
            className="pl-8"
          />
        </div>
        <div className="max-h-64 overflow-x-auto overflow-y-auto">
          {filtered.length === 0 ? (
            <p className="px-2 py-3 text-center text-sm text-muted-foreground">No items found</p>
          ) : (
            filtered.map((item) => {
              const selected = String(item.id) === value
              return (
                <button
                  key={item.id}
                  type="button"
                  onClick={() => choose(String(item.id))}
                  className={`flex w-max min-w-full items-center rounded-md px-2 py-1.5 text-left text-sm whitespace-nowrap hover:bg-accent hover:text-accent-foreground ${selected ? 'bg-accent font-medium' : ''}`}
                >
                  {item.name} ({item.sku})
                  {item.unit_of_measure === 'yard' ? ' - Yard' : ''}
                </button>
              )
            })
          )}
        </div>
        <p className="px-1 text-xs text-muted-foreground">
          {filtered.length} of {items.length} items
        </p>
      </PopoverContent>
    </Popover>
  )
}

type PurchaseOrderFormProps = {
  onClose: () => void
  /** When provided, the form edits this (still "ordered") purchase order. */
  po?: PurchaseOrderWithItems
}

export default function PurchaseOrderForm({ onClose, po }: PurchaseOrderFormProps) {
  const isEditing = Boolean(po)
  const [newOrderNumber] = useState(() => `PO-${Date.now().toString().slice(-8)}`)
  const createPO = useCreatePurchaseOrder()
  const updatePO = useUpdatePurchaseOrder()
  const { data: suppliers } = useSuppliers()
  const { data: inventoryItems = [] } = useInventory()

  const {
    register,
    control,
    handleSubmit,
    setValue,
    formState: { errors, isSubmitting },
  } = useForm<PurchaseOrderFormInput, unknown, PurchaseOrderFormValues>({
    resolver: zodResolver(purchaseOrderSchema),
    defaultValues: po
      ? {
          po_number: po.po_number,
          supplier_id: po.supplier_id ?? '',
          notes: po.notes ?? '',
          items: po.purchase_order_items.map((line) => ({
            sku: line.sku,
            inventory_item_id: line.inventory_item_id ?? undefined,
            quantity_ordered: Number(line.quantity_ordered),
            unit_cost: Number(line.unit_cost ?? 0),
          })),
        }
      : {
          po_number: newOrderNumber,
          supplier_id: '',
          notes: '',
          items: [{ sku: '', quantity_ordered: 1, unit_cost: 0 }],
        },
  })

  const { fields, append, remove } = useFieldArray({ control, name: 'items' })
  const items = useWatch({ control, name: 'items' }) ?? []

  const total = items.reduce((sum, item) => {
    const qty = Number(item.quantity_ordered) || 0
    const cost = Number(item.unit_cost) || 0
    return sum + qty * cost
  }, 0)

  function handlePickInventoryItem(index: number, inventoryItemId: string) {
    const item = inventoryItems.find((i) => String(i.id) === inventoryItemId)
    if (!item) return
    setValue(`items.${index}.inventory_item_id`, item.id)
    setValue(`items.${index}.sku`, item.sku)
    // A purchase order records what we PAY the supplier (unit cost),
    // not the selling price.
    setValue(`items.${index}.unit_cost`, Number(item.unit_cost ?? 0))
  }

  async function onSubmit(values: PurchaseOrderFormValues) {
    try {
      const payload = {
        po_number: values.po_number,
        supplier_id: values.supplier_id || undefined,
        notes: values.notes || undefined,
        items: values.items.map((item) => ({
          sku: item.sku,
          inventory_item_id: item.inventory_item_id,
          quantity_ordered: item.quantity_ordered,
          unit_cost: item.unit_cost,
          currency: 'GHC',
        })),
      }
      if (po) {
        await updatePO.mutateAsync({ id: po.id, ...payload })
        toast.success(`PO #${values.po_number} updated`)
      } else {
        await createPO.mutateAsync(payload)
        toast.success(`PO #${values.po_number} created`)
      }
      onClose()
    } catch (err) {
      const message = err instanceof Error ? err.message : 'Unknown error'
      toast.error(`Failed to create purchase order: ${message}`)
    }
  }

  return (
    <form onSubmit={handleSubmit(onSubmit)} className="space-y-4">
      <div className="grid gap-4 md:grid-cols-2">
        <div>
          <Label htmlFor="po-number" className="mb-1 block">PO number</Label>
          <Input id="po-number" {...register('po_number')} />
          {errors.po_number && <p className="text-red-600 text-sm mt-1">{errors.po_number.message}</p>}
        </div>

        <div>
          <Label className="mb-1 block">Supplier</Label>
          <Controller
            control={control}
            name="supplier_id"
            render={({ field }) => (
              <Select value={field.value} onValueChange={field.onChange}>
                <SelectTrigger className="w-full">
                  <SelectValue placeholder="Select a supplier (optional)">
                    {(value: string) => suppliers?.find((s) => s.id === value)?.name}
                  </SelectValue>
                </SelectTrigger>
                <SelectContent>
                  {suppliers?.map((s) => (
                    <SelectItem key={s.id} value={s.id}>{s.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            )}
          />
        </div>
      </div>

      <div className="space-y-3">
        <div className="flex items-center justify-between">
          <Label className="block">Line items</Label>
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => append({ sku: '', quantity_ordered: 1, unit_cost: 0 })}
          >
            + Add line
          </Button>
        </div>

        {fields.map((field, index) => (
          <div key={field.id} className="rounded-xl border border-slate-200 p-3 space-y-3">
            <div>
              <Label className="mb-1 block text-xs">Inventory item</Label>
              <InventoryItemPicker
                items={inventoryItems}
                value={items[index]?.inventory_item_id != null ? String(items[index].inventory_item_id) : ''}
                onPick={(id) => handlePickInventoryItem(index, id)}
              />
            </div>

            <div className="grid gap-3 md:grid-cols-3">
              <div>
                <Label className="mb-1 block text-xs">SKU</Label>
                <Input {...register(`items.${index}.sku`)} placeholder="e.g. LAPTOP-CHARGER" />
                {errors.items?.[index]?.sku && (
                  <p className="text-red-600 text-xs mt-1">{errors.items[index]?.sku?.message}</p>
                )}
              </div>
              <div>
                <Label className="mb-1 block text-xs">
                  Quantity{items[index]?.inventory_item_id
                    ? inventoryItems.find((item) => String(item.id) === String(items[index].inventory_item_id))?.unit_of_measure === 'yard'
                      ? ' (yards)'
                      : ''
                    : ''}
                </Label>
                <Input
                  type="number"
                  min={items[index]?.inventory_item_id
                    && inventoryItems.find((item) => String(item.id) === String(items[index].inventory_item_id))?.unit_of_measure === 'yard'
                    ? '0.01'
                    : '1'}
                  step={items[index]?.inventory_item_id
                    && inventoryItems.find((item) => String(item.id) === String(items[index].inventory_item_id))?.unit_of_measure === 'yard'
                    ? '0.01'
                    : '1'}
                  {...register(`items.${index}.quantity_ordered`)}
                />
                {errors.items?.[index]?.quantity_ordered && (
                  <p className="text-red-600 text-xs mt-1">{errors.items[index]?.quantity_ordered?.message}</p>
                )}
              </div>
              <div>
                <Label className="mb-1 block text-xs">
                  {items[index]?.inventory_item_id
                    && inventoryItems.find((item) => String(item.id) === String(items[index].inventory_item_id))?.unit_of_measure === 'yard'
                    ? 'Cost per yard'
                    : 'Unit cost'}
                </Label>
                <Input
                  type="number"
                  min="0"
                  step="0.01"
                  {...register(`items.${index}.unit_cost`)}
                />
              </div>
            </div>

            {fields.length > 1 && (
              <Button
                type="button"
                variant="ghost"
                size="sm"
                className="text-red-600 hover:text-red-700"
                onClick={() => remove(index)}
              >
                Remove line
              </Button>
            )}
          </div>
        ))}
        {errors.items && !Array.isArray(errors.items) && (
          <p className="text-red-600 text-sm">{errors.items.message as string}</p>
        )}
      </div>

      <div>
        <Label htmlFor="notes" className="mb-1 block">Notes</Label>
        <Input id="notes" {...register('notes')} placeholder="Optional" />
      </div>

      <div className="rounded-2xl border border-indigo-100 bg-indigo-50 p-3">
        <p className="text-[10px] uppercase tracking-[0.2em] text-indigo-600">Estimated total</p>
        <p className="mt-1 text-lg font-semibold text-slate-900">GHC {total.toFixed(2)}</p>
      </div>

      <Button type="submit" className="w-full bg-indigo-600 hover:bg-indigo-700" disabled={isSubmitting}>
        {isSubmitting ? (isEditing ? 'Saving...' : 'Creating...') : isEditing ? 'Save Changes' : 'Record Purchase'}
      </Button>
    </form>
  )
}