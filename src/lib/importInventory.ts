import { z } from 'zod'

export const csvRowSchema = z.object({
  name: z.string().min(1, 'Name is required'),
  sku: z.string().optional().default(''),
  category: z.string().optional().default(''),
  type: z.string().optional().default(''),
  brand: z.string().optional().default(''),
  color: z.string().optional().default(''),
  size: z.string().optional().default(''),
  quantity: z.coerce.number().int().min(0, 'Quantity cannot be negative').default(0),
  reorder_level: z.coerce.number().int().min(0, 'Reorder level cannot be negative').default(0),
  unit_price: z.coerce.number().min(0, 'Price cannot be negative').optional(),
  unit_cost: z.coerce.number().min(0, 'Cost cannot be negative').optional(),
  supplier: z.string().optional().default(''),
  location_id: z.string().optional().default(''),
})

export type CSVImportRow = z.infer<typeof csvRowSchema>

export interface ParsedCSVRecord {
  line: number
  values: string[]
}

export interface ParsedCSVRecords {
  records: ParsedCSVRecord[]
  errors: { row: number; message: string }[]
}

export interface ParsedCSVResult {
  rows: CSVImportRow[]
  errors: { row: number; message: string }[]
}

export function normalizeCSVHeader(header: string): string {
  const normalized = header.trim().toLowerCase().replace(/[^a-z_]/g, '')
  const aliases: Record<string, string> = {
    productname: 'name',
    cost: 'unit_cost',
    costprice: 'unit_cost',
    purchaseprice: 'unit_cost',
    unitcost: 'unit_cost',
    sellingprice: 'unit_price',
    unitsellingprice: 'unit_price',
    retailprice: 'unit_price',
    price: 'unit_price',
    qty: 'quantity',
  }
  return aliases[normalized] ?? normalized
}

export function parseCSVRecords(csvText: string): ParsedCSVRecords {
  const text = csvText.replace(/^\uFEFF/, '')
  const records: ParsedCSVRecord[] = []
  const errors: ParsedCSVRecords['errors'] = []
  let values: string[] = []
  let value = ''
  let inQuotes = false
  let afterQuote = false
  let line = 1
  let recordLine = 1

  const finishValue = () => {
    values.push(value.trim())
    value = ''
    afterQuote = false
  }

  const finishRecord = () => {
    finishValue()
    if (values.some((entry) => entry !== '')) {
      records.push({ line: recordLine, values })
    }
    values = []
    recordLine = line + 1
  }

  for (let i = 0; i < text.length; i++) {
    const character = text[i]

    if (inQuotes) {
      if (character === '"') {
        if (text[i + 1] === '"') {
          value += '"'
          i++
        } else {
          inQuotes = false
          afterQuote = true
        }
      } else if (character === '\r' || character === '\n') {
        if (character === '\r' && text[i + 1] === '\n') i++
        value += '\n'
        line++
      } else {
        value += character
      }
      continue
    }

    if (afterQuote && character !== ',' && character !== '\r' && character !== '\n' && !/\s/.test(character)) {
      errors.push({ row: recordLine, message: 'Unexpected character after a quoted value' })
      return { records: [], errors }
    }

    if (character === '"' && value.trim() === '') {
      value = ''
      inQuotes = true
    } else if (character === ',') {
      finishValue()
    } else if (character === '\r' || character === '\n') {
      if (character === '\r' && text[i + 1] === '\n') i++
      finishRecord()
      line++
      recordLine = line
    } else if (!afterQuote) {
      value += character
    }
  }

  if (inQuotes) {
    errors.push({ row: recordLine, message: 'Unclosed quoted value' })
    return { records: [], errors }
  }

  if (values.length > 0 || value.length > 0 || afterQuote) {
    finishRecord()
  }

  return { records, errors }
}

export function parseCSVText(csvText: string): ParsedCSVResult {
  const parsed = parseCSVRecords(csvText)
  if (parsed.errors.length > 0) return { rows: [], errors: parsed.errors }
  if (parsed.records.length < 2) {
    return { rows: [], errors: [{ row: 0, message: 'CSV must have a header row and at least one data row' }] }
  }

  const headers = parsed.records[0].values.map(normalizeCSVHeader)
  const rows: CSVImportRow[] = []
  const errors: ParsedCSVResult['errors'] = []

  for (const record of parsed.records.slice(1)) {
    if (record.values.length !== headers.length) {
      errors.push({
        row: record.line,
        message: `Expected ${headers.length} columns but found ${record.values.length}`,
      })
      continue
    }

    const rowData: Record<string, string> = {}
    headers.forEach((header, index) => {
      const value = record.values[index]
      if ((header === 'unit_cost' || header === 'unit_price') && value === '') return
      rowData[header] = value
    })

    const result = csvRowSchema.safeParse(rowData)
    if (result.success) {
      rows.push(result.data)
    } else {
      errors.push({
        row: record.line,
        message: result.error.issues.map((issue) => `${issue.path.join('.')}: ${issue.message}`).join('; '),
      })
    }
  }

  return { rows, errors }
}
