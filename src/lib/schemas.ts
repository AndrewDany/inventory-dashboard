import { z } from 'zod'

export const inventoryItemSchema = z.object({
  name: z.string().min(1, 'Name is required'),
  sku: z.string().default(''),
  category: z.string().optional(),
  type: z.string().optional().nullable(),
  brand: z.string().optional().nullable(),
  color: z.string().optional().nullable(),
  size: z.string().optional().nullable(),
  quantity: z.coerce.number().min(0, 'Quantity cannot be negative'),
  reorder_level: z.coerce.number().min(0, 'Reorder level cannot be negative'),
  unit_price: z.coerce.number().min(0, 'Price cannot be negative').optional(),
  unit_cost: z.coerce.number().min(0, 'Cost cannot be negative').optional(),
  supplier: z.string().optional(),
  location_id: z.string().optional(),
  unit_type: z.enum(['unit', 'box', 'weight']).default('unit'),
  unit_of_measure: z.enum(['kg', 'yard']).nullable().optional(),
  units_per_box: z.coerce.number().positive('Must be greater than 0').nullable().optional(),
  bundle_yards: z.coerce.number().min(0).nullable().optional(),
  bundle_price: z.coerce.number().min(0).nullable().optional(),
  bundle_cost: z.coerce.number().min(0).nullable().optional(),
  bundle_quantity: z.coerce.number().min(0).optional(),
  yard_quantity: z.coerce.number().min(0).optional(),
  cut_size_mm: z.coerce.number().min(0).nullable().optional(),
})

export type InventoryFormInput = z.input<typeof inventoryItemSchema>
export type InventoryFormValues = z.output<typeof inventoryItemSchema>