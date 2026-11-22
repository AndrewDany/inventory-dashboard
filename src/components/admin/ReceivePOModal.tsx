import { useState } from 'react'
import { useReceivePurchaseOrder } from '../../hooks/usePurchaseOrders'
import { useLocations } from '../../hooks/useLocations'
import { useInventory } from '../../hooks/useInventory'
import { Label } from '@/components/ui/label'
import { Input } from '@/components/ui/input'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { PurchaseOrderWithItems } from '../../hooks/usePurchaseOrders'

export default function ReceivePOModal({
  po,
  onClose,
}: {
  po: PurchaseOrderWithItems
  onClose: () => void
}) {
  const { data: locations } = useLocations()
  const { data: inventoryItems = [] } = useInventory()
  const receivePO = useReceivePurchaseOrder()

  const [locationId, setLocationId] = useState('')
  const [quantities, setQuantities] = useState<Record<string, number>>(
    Object.fromEntries(
      po.purchase_order_items.map((item) => [item.id, item.quantity_ordered - item.quantity_received])
    )
  )

  async function handleReceive() {
    if (!locationId) return

    const items = po.purchase_order_items
      .filter((item) => quantities[item.id] > 0)
      .map((item) => ({
        sku: item.sku,
        quantity_received: quantities[item.id],
        unit_cost: item.unit_cost ?? 0,
      }))

    await receivePO.mutateAsync({ po_id: po.id, location_id: locationId, items })
    onClose()
  }

  return (
    <div className="space-y-4">
      <div>
        <Label className="mb-1 block">Receiving Location</Label>
        <Select value={locationId} onValueChange={(v) => setLocationId(v ?? '')}>
          <SelectTrigger className="w-full">
            <SelectValue placeholder="Select a location">
              {(value: string) => locations?.find((loc) => loc.id === value)?.name ?? value}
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
      </div>

      <div className="space-y-3">
        <Label>Quantities to Receive</Label>
        {po.purchase_order_items.map((item) => {
          const remaining = item.quantity_ordered - item.quantity_received
          const inventoryItem = inventoryItems.find((candidate) =>
            candidate.sku === item.sku ||
            (item.inventory_item_id != null && String(candidate.id) === String(item.inventory_item_id))
          )
          const isYardItem = inventoryItem?.unit_of_measure === 'yard'
          return (
            <div key={item.id} className="flex items-center justify-between gap-3 border border-gray-100 rounded-lg p-3">
              <div>
                <p className="text-sm font-medium">{item.sku}</p>
                <p className="text-xs text-gray-500">
                  {remaining} {isYardItem ? 'yards' : ''} remaining of {item.quantity_ordered}{isYardItem ? ' yards' : ''}
                </p>
              </div>
              <Input
                type="number"
                min={0}
                max={remaining}
                step={isYardItem ? '0.01' : '1'}
                className="w-24"
                value={quantities[item.id] ?? 0}
                onChange={(e) =>
                  setQuantities((prev) => ({
                    ...prev,
                    [item.id]: (() => {
                      const value = Number(e.target.value)
                      if (!Number.isFinite(value)) return 0
                      return Math.max(0, Math.min(value, remaining))
                    })(),
                  }))
                }
              />
            </div>
          )
        })}
      </div>

      <div className="flex justify-end gap-3 pt-2">
        <Button type="button" variant="outline" onClick={onClose}>
          Cancel
        </Button>
        <Button
          onClick={handleReceive}
          disabled={!locationId || receivePO.isPending}
        >
          {receivePO.isPending ? 'Receiving...' : 'Confirm Receipt'}
        </Button>
      </div>
    </div>
  )
}