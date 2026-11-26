import { useState, useMemo, useRef, useEffect, lazy, Suspense } from 'react'
import { Plus, Minus, Trash2, ScanLine, Receipt, Printer, Mail, MessageCircle, Send, Share2, WifiOff, Download } from 'lucide-react'
import { toast } from 'sonner'
import { useInventory } from '../hooks/useInventory'
import type { InventoryItem } from '../types/inventory'
import { useLocations } from '../hooks/useLocations'
import {
  defaultSellMode,
  isYardCutItem,
  isYardItem,
  lineSubtotal,
  pricePerBaseUnit,
  usePointOfSaleCheckout,
  type CartLine,
} from '../hooks/usePointOfSale'
import { api } from '../lib/apiClient'
import { prepareInvoiceBlob, type InvoiceData } from '../lib/generateInvoice'
const BarcodeScanner = lazy(() => import('../components/inventory/BarcodeScanner'))
import PageLayout from '../components/layout/PageLayout'
import Modal from '../components/ui/Modal'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { useLanguage } from '@/contexts/LanguageContext'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'

function dateInputValue(date: Date): string {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

export default function PointOfSale() {
  const { t } = useLanguage()
  const { data: items } = useInventory()
  const { data: locations } = useLocations()
  const checkout = usePointOfSaleCheckout()

  const [search, setSearch] = useState('')
  const [cart, setCart] = useState<CartLine[]>([])
  const [discountItemId, setDiscountItemId] = useState<string | null>(null)
  const [showScanner, setShowScanner] = useState(false)
  const [locationId, setLocationId] = useState('')
  const [customerName, setCustomerName] = useState('')
  const [customerEmail, setCustomerEmail] = useState('')
  const [customerPhone, setCustomerPhone] = useState('')
  const [customerVerified, setCustomerVerified] = useState(false)
  const [isVerifyingCustomer, setIsVerifyingCustomer] = useState(false)
  const [shippingAddress, setShippingAddress] = useState('')
  const [paymentStatus, setPaymentStatus] = useState('Cash')
  const [depositAmount, setDepositAmount] = useState('')
  const [depositMethod, setDepositMethod] = useState('Cash')
  const [dueDate, setDueDate] = useState(() => {
    const date = new Date()
    date.setDate(date.getDate() + 30)
    return dateInputValue(date)
  })
  const [customerCredit, setCustomerCredit] = useState<{ credit_limit: number; outstanding_balance: number } | null>(null)
  const [invoiceData, setInvoiceData] = useState<InvoiceData | null>(null)
  const [invoiceFile, setInvoiceFile] = useState<File | null>(null)
  const [invoiceUrl, setInvoiceUrl] = useState<string | null>(null)
  const [invoiceFrameReady, setInvoiceFrameReady] = useState(false)
  const [invoiceNumber, setInvoiceNumber] = useState('')
  const [invoiceShareText, setInvoiceShareText] = useState('')
  const [invoiceCount, setInvoiceCount] = useState(() => {
    const today = new Date().toISOString().slice(0, 10)
    const stored = JSON.parse(localStorage.getItem('pos_invoice_daily_count') || 'null') as { date?: string; count?: number } | null
    return stored?.date === today ? Number(stored.count || 0) : 0
  })
  const [showInvoiceModal, setShowInvoiceModal] = useState(false)
  const iframeRef = useRef<HTMLIFrameElement>(null)

  const [isOnline, setIsOnline] = useState(navigator.onLine)

  useEffect(() => {
    function handleOnline() {
      setIsOnline(true)
      toast.success('Back online.')
    }
    function handleOffline() {
      setIsOnline(false)
      toast.error('No internet connection. Sales cannot be completed while offline.')
    }
    window.addEventListener('online', handleOnline)
    window.addEventListener('offline', handleOffline)
    return () => {
      window.removeEventListener('online', handleOnline)
      window.removeEventListener('offline', handleOffline)
    }
  }, [])

  useEffect(() => {
    if (!showInvoiceModal || !invoiceData) return

    let active = true
    let generatedUrl: string | null = null
    void prepareInvoiceBlob(invoiceData).then((blob) => {
      const file = new File([blob], `invoice-${invoiceData.invoiceNumber}.pdf`, { type: 'application/pdf' })
      const url = URL.createObjectURL(blob)
      generatedUrl = url
      if (!active) {
        URL.revokeObjectURL(url)
        return
      }
      setInvoiceFile(file)
      setInvoiceFrameReady(false)
      setInvoiceUrl(url)
    }).catch((error: unknown) => {
      if (active) toast.error(error instanceof Error ? error.message : 'Unable to prepare invoice PDF')
    })

    return () => {
      active = false
      if (generatedUrl) URL.revokeObjectURL(generatedUrl)
    }
  }, [showInvoiceModal, invoiceData])

  const filteredItems = useMemo(() => {
    if (!search) return []
    const terms = search.toLowerCase().trim().split(/\s+/).filter(Boolean)
    return (items ?? []).filter(
      (item) => {
        const searchableValues = [
          item.name,
          item.sku,
          item.category,
          item.type,
          item.brand,
          item.color,
          item.size,
          item.unit_of_measure,
          item.unit_of_measure === 'yard' && item.bundle_price != null ? 'bundle' : '',
        ].map((value) => String(value ?? '').toLowerCase())

        return terms.every((term) => searchableValues.some((value) => value.includes(term)))
      }
    )
  }, [items, search])

  function availableStock(item: InventoryItem, sellMode?: CartLine['sellMode']): number {
    if (isYardItem(item)) {
      if (sellMode === 'bundle') {
        return Number(item.bundle_quantity ?? 0)
      }
      if (sellMode === 'yard' || sellMode === 'cut') {
        return Number(item.yard_quantity ?? item.quantity ?? 0)
      }
    }
    return Number(item.quantity ?? 0)
  }

  function addToCart(item: (typeof filteredItems)[number], requestedSellMode?: CartLine['sellMode']) {
    const existingLine = cart.find((line) => line.item.id === item.id)
    const sellMode = requestedSellMode ?? existingLine?.sellMode ?? defaultSellMode(item)
    const available = availableStock(item, sellMode)
    const isChangingSellMode = Boolean(existingLine && existingLine.sellMode !== sellMode)
    const existingStockQty = existingLine && !isChangingSellMode ? existingLine.quantity : 0
    const addedStockQty = 1

    if (existingStockQty + addedStockQty > available) {
      const unitLabel = sellMode === 'bundle' ? 'bundles' : sellMode === 'cut' ? 'cuts' : sellMode === 'yard' ? 'yards' : 'units'
      toast.warning(`Only ${available} ${unitLabel} of ${item.sku} available in stock.`)
      return
    }

    setCart((prev) => {
      const existing = prev.find((line) => line.item.id === item.id)
      if (existing) {
        return prev.map((line) =>
          line.item.id === item.id
            ? { ...line, quantity: isChangingSellMode ? 1 : line.quantity + 1, sellMode }
            : line
        )
      }
      return [...prev, { item, quantity: 1, sellMode }]
    })
    setSearch('')
  }

  function updateQty(itemId: string, delta: number) {
    setCart((prev) =>
      prev
        .map((line) => (line.item.id === itemId ? { ...line, quantity: line.quantity + delta } : line))
        .filter((line) => line.quantity > 0)
    )
  }

  function removeLine(itemId: string) {
    setCart((prev) => prev.filter((line) => line.item.id !== itemId))
    if (discountItemId === itemId) setDiscountItemId(null)
  }

  const subtotal = cart.reduce((sum, line) => sum + line.quantity * pricePerBaseUnit(line), 0)
  const grandTotal = cart.reduce((sum, line) => sum + lineSubtotal(line), 0)
  const discountTotal = subtotal - grandTotal
  const depositValue = Number(depositAmount) || 0
  const balanceLeft = Math.max(0, grandTotal - depositValue)

  async function handleCheckout() {
    if (cart.length === 0 || !locationId) return

    if (!navigator.onLine) {
      toast.error('You are offline. Check your internet connection and try again.')
      return
    }

    if (customerPhone && !/^\d{9}$/.test(customerPhone)) {
      toast.error('Contact phone must contain 9 digits after +233.')
      return
    }

    if (customerPhone && !customerName.trim()) {
      toast.error('Enter the customer name before completing the first purchase.')
      return
    }

    if (paymentStatus === 'Credit') {
      if (!customerVerified || !customerCredit) {
        toast.error('Verify an existing customer before making a credit sale.')
        return
      }
      if (!dueDate) {
        toast.error('Choose a due date for this credit sale.')
        return
      }
      if (customerCredit.credit_limit <= 0) {
        toast.error('This customer has no credit limit. Ask an admin to set one.')
        return
      }
      if (depositAmount !== '' && (!Number.isFinite(Number(depositAmount)) || Number(depositAmount) < 0)) {
        toast.error('Enter a valid initial deposit amount.')
        return
      }
      if (depositValue >= grandTotal - 0.001 && grandTotal > 0 && depositValue > 0) {
        toast.error('The initial deposit must be less than the total. Use Cash or Mobile Money for a full payment.')
        return
      }
      if (balanceLeft + customerCredit.outstanding_balance > customerCredit.credit_limit + 0.001) {
        toast.error('The balance left exceeds the customer’s available credit.')
        return
      }
    }

    if (customerEmail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(customerEmail)) {
      toast.error('Enter a valid email address.')
      return
    }

    const hasOversell = cart.some((line) =>
      line.quantity > availableStock(line.item, line.sellMode)
    )
    if (hasOversell) {
      toast.error('One or more items exceed available stock at this location.')
      return
    }

    try {
      const nextCount = invoiceCount + 1
      const invoice = await checkout.mutateAsync({
        cart,
        invoiceCount: nextCount,
        locationId,
        customerName: customerName || undefined,
        customerEmail: customerEmail || undefined,
        customerPhone: customerPhone ? `0${customerPhone}` : undefined,
        shippingAddress: shippingAddress || undefined,
        paymentStatus,
        dueDate: paymentStatus === 'Credit' ? dueDate : undefined,
        depositAmount: paymentStatus === 'Credit' && depositValue > 0 ? depositValue : undefined,
        depositMethod: paymentStatus === 'Credit' && depositValue > 0 ? depositMethod : undefined,
        companyName: 'samdamventures.com',
      })
      localStorage.setItem('pos_invoice_daily_count', JSON.stringify({
        date: new Date().toISOString().slice(0, 10),
        count: nextCount,
      }))
      setInvoiceCount(nextCount)
      setInvoiceNumber(invoice.invoiceNumber)
      setInvoiceShareText(invoice.shareText)
      setInvoiceData(invoice.invoiceData)
      setInvoiceFile(null)
      setInvoiceUrl(null)
      setShowInvoiceModal(true)
      setCart([])
      setDiscountItemId(null)
      setCustomerName('')
      setCustomerEmail('')
      setCustomerPhone('')
      setCustomerVerified(false)
      setShippingAddress('')
      setPaymentStatus('Cash')
      setDepositAmount('')
      setDepositMethod('Cash')
      setCustomerCredit(null)
    } catch {
      // Error handled by mutation's onError toast
    }
  }

  async function verifyCustomer() {
    if (!/^\d{9}$/.test(customerPhone)) {
      toast.error('Enter 9 digits after +233 to verify the customer.')
      return
    }

    setIsVerifyingCustomer(true)
    try {
      const customer = await api.get<{
        full_name: string
        phone: string
        email: string | null
        delivery_address: string | null
        credit_limit: number
        outstanding_balance: number
      } | null>(`/customers?phone=0${customerPhone}`)

      if (!customer) {
        setCustomerVerified(false)
        setCustomerCredit(null)
        toast.info('New customer. Enter their name, then complete the purchase to register them.')
        return
      }

      setCustomerName(customer.full_name)
      setCustomerEmail(customer.email ?? '')
      setShippingAddress(customer.delivery_address ?? '')
      setCustomerCredit({
        credit_limit: Number(customer.credit_limit) || 0,
        outstanding_balance: Number(customer.outstanding_balance) || 0,
      })
      setCustomerVerified(true)
      toast.success(`Customer verified: ${customer.full_name}`)
    } catch (error) {
      const message = error instanceof Error ? error.message : 'Customer verification failed'
      toast.error(message)
    } finally {
      setIsVerifyingCustomer(false)
    }
  }

  function handlePrint() {
    if (invoiceFrameReady && iframeRef.current) {
      iframeRef.current.contentWindow?.print()
    } else {
      toast.info('The invoice preview is still loading.')
    }
  }

  function downloadInvoicePdf() {
    if (!invoiceUrl) return
    const link = document.createElement('a')
    link.href = invoiceUrl
    link.download = `invoice-${invoiceNumber}.pdf`
    link.click()
  }

  async function shareInvoice(channel: 'whatsapp' | 'telegram' | 'email') {
    if (!invoiceFile) {
      toast.info('The invoice PDF is still being prepared.')
      return
    }

    if (channel === 'whatsapp' && navigator.share && navigator.canShare?.({ files: [invoiceFile] })) {
      try {
        await navigator.share({
          title: `Invoice ${invoiceNumber}`,
          text: invoiceShareText,
          files: [invoiceFile],
        })
        return
      } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') return
      }
    }

    if (invoiceUrl) downloadInvoicePdf()

    const message = encodeURIComponent(invoiceShareText || `Invoice ${invoiceNumber}`)
    const targetUrls: Record<'whatsapp' | 'telegram' | 'email', string> = {
      whatsapp: `https://wa.me/?text=${message}`,
      telegram: `https://t.me/share/url?url=&text=${message}`,
      email: `https://mail.google.com/mail/?view=cm&fs=1&su=${encodeURIComponent(`Invoice ${invoiceNumber}`)}&body=${message}`,
    }

    if (channel === 'email') {
      const popup = window.open(targetUrls.email, '_blank')
      if (popup) popup.opener = null
      else window.location.href = targetUrls.email
    } else {
      const popup = window.open(targetUrls[channel], '_blank')
      if (popup) popup.opener = null
      else window.location.href = targetUrls[channel]
    }

    toast.info(`Attach the downloaded invoice PDF in ${channel === 'email' ? 'your email' : channel}.`)
  }

  async function handleNativeShare() {
    if (!navigator.share) {
      try {
        await navigator.clipboard.writeText(invoiceShareText || `Invoice ${invoiceNumber}`)
        toast.success('Invoice details copied. Choose WhatsApp, Telegram, or Email to share.')
      } catch {
        toast.info('Choose WhatsApp, Telegram, or Email to share this invoice.')
      }
      return
    }
    try {
      const pdfBlob = invoiceUrl ? await fetch(invoiceUrl).then((response) => response.blob()) : null
      const pdfFile = pdfBlob ? new File([pdfBlob], `invoice-${invoiceNumber}.pdf`, { type: 'application/pdf' }) : null
      const shareData = pdfFile && navigator.canShare?.({ files: [pdfFile] })
        ? { title: `Invoice ${invoiceNumber}`, text: invoiceShareText, files: [pdfFile] }
        : { title: `Invoice ${invoiceNumber}`, text: invoiceShareText }
      await navigator.share(shareData)
    } catch {
      // The share sheet may be closed without completing the share.
    }
  }

  function getUnitLabel(item: InventoryItem): string {
    if (item.unit_of_measure) {
      return item.unit_of_measure
    }
    return item.unit_type === 'weight' ? 'unit' : 'piece'
  }

  return (
    <PageLayout title="Point of Sale">
      {!isOnline && (
        <div className="mb-4 flex items-center gap-2 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700">
          <WifiOff size={16} />
          You're offline. Sales cannot be completed until your connection is restored.
        </div>
      )}
      <div className="mb-4 flex items-center justify-between rounded-lg border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 px-4 py-3">
        <div>
          <p className="text-[10px] font-semibold uppercase tracking-[0.2em] text-slate-500 dark:text-slate-400">Invoices issued</p>
          <p className="text-2xl font-bold text-slate-900 dark:text-slate-100">{invoiceCount}</p>
        </div>
        <p className="text-xs text-slate-500 dark:text-slate-400">Next invoice: {invoiceCount + 1}</p>
      </div>
      <div className="grid grid-cols-1 lg:grid-cols-4 gap-6">
        {/* Left: search + item results (3/4 width) */}
        <div className="lg:col-span-3 space-y-4">
          {/* Stage Sale Item */}
          <div className="bg-white dark:bg-slate-900 rounded-lg border border-gray-200 dark:border-slate-800 p-4">
            <h3 className="text-sm font-semibold text-gray-900 dark:text-slate-100 mb-3">{t('Stage Sale Item')}</h3>
            <div className="flex gap-3">
              <Input
                placeholder={t('Select Available Product SKU...')}
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                className="flex-1"
              />
              <Button variant="outline" size="icon" onClick={() => setShowScanner(true)}>
                <ScanLine size={16} />
              </Button>
            </div>

            {showScanner && (
              <Suspense fallback={null}>
                <BarcodeScanner
                  onClose={() => setShowScanner(false)}
                  onScan={(code) => {
                    const match = items?.find((i) => i.sku === code)
                    if (match) addToCart(match)
                    setShowScanner(false)
                  }}
                />
              </Suspense>
            )}

            {filteredItems.length > 0 && (
              <div className="mt-3 max-h-96 overflow-y-auto bg-white dark:bg-slate-900 rounded-lg border border-gray-200 dark:border-slate-800 divide-y dark:divide-slate-800">
                {filteredItems.map((item) => (
                  <div key={item.id}>
                    <button
                      onClick={() => addToCart(item)}
                      className="w-full flex justify-between items-center p-3 hover:bg-gray-50 dark:hover:bg-slate-800 text-left"
                    >
                      <div>
                        <p className="text-sm font-medium text-slate-900 dark:text-slate-100">{item.name}</p>
                        <p className="text-xs text-gray-500 dark:text-slate-400">
                          {item.sku}
                          {[item.brand, item.type, item.color, item.size].filter(Boolean).length > 0 &&
                            ` · ${[item.brand, item.type, item.color, item.size].filter(Boolean).join(' / ')}`}
                          {` · ${item.quantity} ${getUnitLabel(item)} in stock`}
                        </p>
                      </div>
                      <span className="text-sm font-medium text-slate-900 dark:text-slate-100">
                        GHC {Number(item.unit_price ?? 0).toFixed(2)}{item.unit_of_measure === 'yard' ? ' / yard' : ''}
                      </span>
                    </button>
                    {item.unit_of_measure === 'yard'
                      && item.bundle_price != null
                      && Number(item.yard_quantity ?? item.quantity ?? 0) > 0 && (
                      <button
                        onClick={() => addToCart(item, 'yard')}
                        className="w-full flex justify-between items-center border-t border-gray-100 bg-slate-50 p-3 pl-8 text-left hover:bg-gray-100 dark:border-slate-800 dark:bg-slate-950 dark:hover:bg-slate-800"
                      >
                        <span>
                          <span className="block text-sm font-medium text-slate-800 dark:text-slate-100">Sell {item.name} by yard</span>
                          <span className="text-xs text-gray-500 dark:text-slate-400">
                            {item.yard_quantity ?? item.quantity} yd available
                          </span>
                        </span>
                        <span className="text-sm font-medium text-slate-900 dark:text-slate-100">
                          GHC {Number(item.unit_price ?? 0).toFixed(2)} / yd
                        </span>
                      </button>
                    )}
                    {item.unit_of_measure === 'yard'
                      && item.bundle_price != null
                      && Number(item.bundle_quantity ?? 0) > 0 && (
                      <button
                        onClick={() => addToCart(item, 'bundle')}
                        className="w-full flex justify-between items-center border-t border-gray-100 bg-slate-50 p-3 pl-8 text-left hover:bg-gray-100 dark:border-slate-800 dark:bg-slate-950 dark:hover:bg-slate-800"
                      >
                        <span>
                          <span className="block text-sm font-medium text-slate-800 dark:text-slate-100">{item.name} Bundle</span>
                          <span className="text-xs text-gray-500 dark:text-slate-400">
                            100 yd · {item.bundle_quantity ?? 0} bundles in stock
                          </span>
                        </span>
                        <span className="text-sm font-medium text-slate-900 dark:text-slate-100">
                          GHC {Number(item.bundle_price).toFixed(2)}
                        </span>
                      </button>
                    )}
                  </div>
                ))}
              </div>
            )}
          </div>

          {/* Staged Items Cart Table */}
          <div className="bg-white dark:bg-slate-900 rounded-lg border border-gray-200 dark:border-slate-800 p-4">
            <h3 className="text-sm font-semibold text-gray-900 dark:text-slate-100 mb-3">Staged Items</h3>
            <Table className="min-w-[900px] table-fixed">
              <colgroup>
                <col className="w-[34%]" />
                <col className="w-[21%]" />
                <col className="w-[22%]" />
                <col className="w-[15%]" />
                <col className="w-[8%]" />
              </colgroup>
              <TableHeader>
                <TableRow>
                  <TableHead>Catalog Product Line</TableHead>
                  <TableHead className="text-right">Retail Unit Price</TableHead>
                  <TableHead className="text-right">Checkout Qty</TableHead>
                  <TableHead className="text-right">Subtotal</TableHead>
                  <TableHead className="text-right">Actions</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {cart.length === 0 ? (
                  <TableRow>
                    <TableCell colSpan={5} className="text-center text-gray-400 py-8">
                      Staged item cart is empty. Add SKUs above.
                    </TableCell>
                  </TableRow>
                ) : (
                  cart.map((line) => (
                    <TableRow key={line.item.id}>
                      <TableCell>
                        <div className="flex flex-col">
                          <span className="font-medium">{line.item.name}</span>
                          <div className="flex flex-wrap items-center gap-1 text-xs text-gray-500">
                            <span>{line.item.sku}</span>
                            {[line.item.brand, line.item.type, line.item.color, line.item.size].filter(Boolean).length > 0 && (
                              <span>
                                · {[line.item.brand, line.item.type, line.item.color, line.item.size].filter(Boolean).join(' / ')}
                              </span>
                            )}
                          </div>
                          <div className="mt-2">
                            {discountItemId === line.item.id ? (
                              <div className="space-y-2">
                                <div className="flex flex-wrap gap-1">
                                  {[0, ...Array.from({ length: 20 }, (_, index) => index + 1)].map((amount) => {
                                    const available = amount === 0 || amount <= pricePerBaseUnit(line)
                                    const selected = (line.selectedDiscountAmount ?? 0) === amount
                                    return (
                                      <button
                                        key={amount}
                                        type="button"
                                        disabled={!available}
                                        onClick={() => setCart((prev) => prev.map((current) =>
                                          current.item.id === line.item.id
                                            ? { ...current, selectedDiscountAmount: amount }
                                            : current
                                        ))}
                                        className={`rounded border px-2 py-1 text-xs ${
                                          selected
                                            ? 'border-blue-600 bg-blue-600 text-white'
                                            : 'border-gray-300 text-gray-700 hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-40'
                                        }`}
                                      >
                                        {amount === 0 ? 'None' : `GHC ${amount}`}
                                      </button>
                                    )
                                  })}
                                </div>
                                <div className="flex gap-2">
                                  <Button
                                    type="button"
                                    size="sm"
                                    onClick={() => {
                                      const selectedAmount = line.selectedDiscountAmount ?? 0
                                      setCart((prev) => prev.map((current) =>
                                        current.item.id === line.item.id
                                          ? {
                                              ...current,
                                              discountAmount: selectedAmount || undefined,
                                              selectedDiscountAmount: undefined,
                                            }
                                          : current
                                      ))
                                      setDiscountItemId(null)
                                    }}
                                  >
                                    Apply
                                  </Button>
                                  <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                      setCart((prev) => prev.map((current) =>
                                        current.item.id === line.item.id
                                          ? { ...current, selectedDiscountAmount: undefined }
                                          : current
                                      ))
                                      setDiscountItemId(null)
                                    }}
                                  >
                                    Cancel
                                  </Button>
                                </div>
                              </div>
                            ) : (
                              <button
                                type="button"
                                onClick={() => {
                                  setCart((prev) => prev.map((current) =>
                                    current.item.id === line.item.id
                                      ? { ...current, selectedDiscountAmount: current.discountAmount ?? 0 }
                                      : current
                                  ))
                                  setDiscountItemId(line.item.id)
                                }}
                                className="text-xs font-medium text-blue-600 hover:text-blue-800"
                              >
                                {line.discountAmount
                                  ? `Discount applied: GHC ${line.discountAmount} per unit · Change`
                                  : 'Add discount'}
                              </button>
                            )}
                          </div>
                        </div>
                      </TableCell>
                      <TableCell className="text-right">
                        {line.discountAmount ? (
                          <>
                            <span className="text-xs text-gray-400 line-through">
                              GHC {pricePerBaseUnit(line).toFixed(2)}
                            </span>
                            <br />
                            GHC {Math.max(0, pricePerBaseUnit(line) - line.discountAmount).toFixed(2)}
                          </>
                        ) : (
                          <>GHC {pricePerBaseUnit(line).toFixed(2)}</>
                        )}
                        <span className="text-xs text-gray-400 ml-1">
                          /{isYardItem(line.item)
                            ? line.sellMode === 'bundle'
                              ? 'bundle'
                              : line.sellMode === 'cut'
                                ? `${line.item.cut_size_mm} mm cut`
                                : 'yard'
                            : line.item.unit_of_measure ?? 'unit'}
                        </span>
                      </TableCell>
                      <TableCell className="text-right">
                        <div className="flex items-center justify-end gap-2">
                          {isYardItem(line.item) && (
                            <Select
                              value={line.sellMode ?? 'yard'}
                              onValueChange={(value) => setCart((prev) => prev.map((current) =>
                                current.item.id === line.item.id
                                  ? {
                                      ...current,
                                      quantity: 1,
                                      sellMode: value as CartLine['sellMode'],
                                      discountAmount: undefined,
                                      selectedDiscountAmount: undefined,
                                    }
                                  : current
                              ))}
                            >
                              <SelectTrigger className="h-8 w-24 shrink-0 text-xs">
                                <SelectValue />
                              </SelectTrigger>
                              <SelectContent>
                                <SelectItem value="yard">Yard</SelectItem>
                                {isYardCutItem(line.item) && (
                                  <SelectItem value="cut">{line.item.cut_size_mm} mm cut</SelectItem>
                                )}
                                {line.item.unit_of_measure === 'yard'
                                  && line.item.bundle_price != null
                                  && Number(line.item.bundle_quantity ?? 0) > 0 && (
                                  <SelectItem value="bundle">Bundle (100 yd)</SelectItem>
                                )}
                              </SelectContent>
                            </Select>
                          )}
                          {line.item.unit_type === 'weight' ? (
                            <Input
                              type="number"
                              step={isYardItem(line.item)
                                ? line.sellMode === 'yard' ? '0.01' : '1'
                                : '0.01'}
                              min="0"
                              value={line.quantity}
                              onChange={(e) => {
                                const rawValue = Math.max(0, Number(e.target.value))
                                const val = isYardItem(line.item) && line.sellMode !== 'yard' ? Math.trunc(rawValue) : rawValue
                                setCart((prev) =>
                                  prev
                                    .map((l) => (l.item.id === line.item.id ? { ...l, quantity: val } : l))
                                    .filter((l) => l.quantity > 0)
                                )
                              }}
                              className="w-16 shrink-0 text-right"
                            />
                          ) : (
                            <div className="flex items-center justify-end gap-1">
                              <button
                                onClick={() => updateQty(line.item.id, -1)}
                                className="p-1 text-gray-500 hover:text-gray-700"
                              >
                                <Minus size={14} />
                              </button>
                              <span className="w-6 text-center text-sm">{line.quantity}</span>
                              <button
                                onClick={() => updateQty(line.item.id, 1)}
                                className="p-1 text-gray-500 hover:text-gray-700"
                              >
                                <Plus size={14} />
                              </button>
                            </div>
                          )}
                        </div>
                      </TableCell>
                      <TableCell className="text-right font-medium">
                        GHC {lineSubtotal(line).toFixed(2)}
                      </TableCell>
                      <TableCell className="text-right">
                        <button
                          onClick={() => removeLine(line.item.id)}
                          className="p-1 text-red-500 hover:text-red-700"
                        >
                          <Trash2 size={14} />
                        </button>
                      </TableCell>
                    </TableRow>
                  ))
                )}
              </TableBody>
            </Table>

            {cart.length > 0 && (
              <div className="mt-4 space-y-1 border-t border-gray-100 pt-3">
                <div className="flex justify-between text-sm">
                  <span className="text-gray-600">Subtotal before discounts:</span>
                  <span className="font-medium">GHC {subtotal.toFixed(2)}</span>
                </div>
                {discountTotal > 0 && (
                  <div className="flex justify-between text-sm text-green-700">
                    <span>Item discounts:</span>
                    <span>- GHC {discountTotal.toFixed(2)}</span>
                  </div>
                )}
                <div className="flex justify-between text-sm font-bold">
                  <span className="text-gray-900">Grand Total Paid:</span>
                  <span className="text-lg">GHC {grandTotal.toFixed(2)}</span>
                </div>
              </div>
            )}
          </div>
        </div>

        {/* Right: checkout panel (1/4 width) */}
        <div className="bg-white dark:bg-slate-900 rounded-lg border border-gray-200 dark:border-slate-800 p-4 h-fit space-y-4">
          <h3 className="text-sm font-semibold text-gray-900 dark:text-slate-100">Customer Details</h3>

          {/* Customer Name */}
          <div>
            <Label htmlFor="customer-name" className="mb-1 block">Customer Name</Label>
            <Input
              id="customer-name"
              value={customerName}
              onChange={(e) => setCustomerName(e.target.value)}
              placeholder="John Doe"
            />
          </div>

          {/* Invoicing Email */}
          <div>
            <Label htmlFor="customer-email" className="mb-1 block">Invoicing Email</Label>
            <Input
              id="customer-email"
              type="email"
              value={customerEmail}
              onChange={(e) => setCustomerEmail(e.target.value)}
              placeholder="john@example.com"
              autoComplete="email"
            />
          </div>

          {/* Contact Phone */}
          <div>
            <Label htmlFor="customer-phone" className="mb-1 block">Contact Phone</Label>
            <div className="flex gap-2">
              <div className="flex min-w-0 flex-1">
                <span className="inline-flex items-center rounded-l-lg border border-r-0 border-input bg-slate-50 px-3 text-sm text-slate-600">
                  +233
                </span>
                <Input
                  id="customer-phone"
                  type="tel"
                  inputMode="numeric"
                  pattern="[0-9]{9}"
                  maxLength={14}
                  value={customerPhone}
                  onChange={(e) => {
                    // Accept 241234567, 0241234567 or +233241234567 -> keep 9 digits
                    let digits = e.target.value.replace(/\D/g, '')
                    if (digits.startsWith('233') && digits.length > 9) digits = digits.slice(3)
                    else if (digits.startsWith('0')) digits = digits.slice(1)
                    setCustomerPhone(digits.slice(0, 9))
                    setCustomerVerified(false)
                    setCustomerCredit(null)
                  }}
                  placeholder="241234567"
                  className="rounded-l-none"
                />
              </div>
              <Button type="button" variant="outline" onClick={verifyCustomer} disabled={isVerifyingCustomer || customerPhone.length !== 9}>
                {isVerifyingCustomer ? 'Checking...' : 'Verify'}
              </Button>
            </div>
            <p className="mt-1 text-xs text-slate-500">Enter the number with or without the leading 0.</p>
            {customerVerified && <p className="mt-1 text-xs font-medium text-emerald-600">Customer details verified.</p>}
            {customerVerified && customerCredit && (
              <p className="mt-1 text-xs text-slate-500">
                Credit available: GHC {Math.max(0, customerCredit.credit_limit - customerCredit.outstanding_balance).toFixed(2)}
                {' '}(limit GHC {customerCredit.credit_limit.toFixed(2)})
              </p>
            )}
          </div>

          {/* Delivery Address */}
          <div>
            <Label htmlFor="delivery-address" className="mb-1 block">Delivery Address</Label>
            <Input
              id="delivery-address"
              value={shippingAddress}
              onChange={(e) => setShippingAddress(e.target.value)}
              placeholder="Accra, Ghana"
            />
          </div>

          {/* Location */}
          <div>
            <Label className="mb-1 block">Location</Label>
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

          {/* Payment Method */}
          <div>
            <Label className="mb-1 block">Payment Method</Label>
            <Select value={paymentStatus} onValueChange={(v) => setPaymentStatus(v ?? 'Cash')}>
              <SelectTrigger className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="Cash">Cash</SelectItem>
                <SelectItem value="Mobile Money">Mobile Money</SelectItem>
                <SelectItem value="Credit">Credit</SelectItem>
              </SelectContent>
            </Select>
          </div>

          {paymentStatus === 'Credit' && (
            <div>
              <Label htmlFor="credit-due-date" className="mb-1 block">Payment Due Date</Label>
              <Input
                id="credit-due-date"
                type="date"
                value={dueDate}
                min={dateInputValue(new Date())}
                onChange={(event) => setDueDate(event.target.value)}
              />
              <p className="mt-1 text-xs text-slate-500">Credit sales require a verified customer and available credit.</p>
            </div>
          )}

          {paymentStatus === 'Credit' && (
            <div className="space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-3">
              <div className="flex gap-2">
                <div className="flex-1">
                  <Label htmlFor="credit-deposit" className="mb-1 block">Initial deposit (GHC)</Label>
                  <Input
                    id="credit-deposit"
                    type="number"
                    min="0"
                    step="0.01"
                    inputMode="decimal"
                    placeholder="0.00"
                    value={depositAmount}
                    onChange={(event) => setDepositAmount(event.target.value)}
                  />
                </div>
                <div className="w-32">
                  <Label htmlFor="credit-deposit-method" className="mb-1 block">Paid by</Label>
                  <select
                    id="credit-deposit-method"
                    className="h-8 w-full rounded-lg border border-input bg-background px-2 text-sm"
                    value={depositMethod}
                    onChange={(event) => setDepositMethod(event.target.value)}
                  >
                    <option>Cash</option>
                    <option>Mobile Money</option>
                  </select>
                </div>
              </div>
              <div className="space-y-1 text-sm">
                <div className="flex justify-between text-slate-600">
                  <span>Total</span>
                  <span>GHC {grandTotal.toFixed(2)}</span>
                </div>
                <div className="flex justify-between text-slate-600">
                  <span>Initial deposit</span>
                  <span>− GHC {depositValue.toFixed(2)}</span>
                </div>
                <div className="flex justify-between border-t border-slate-200 pt-1 font-semibold text-slate-900">
                  <span>Balance left to pay</span>
                  <span>GHC {balanceLeft.toFixed(2)}</span>
                </div>
              </div>
              {depositValue > 0 && depositValue >= grandTotal - 0.001 && (
                <p className="text-xs text-rose-600">The deposit must be less than the total. For a full payment use Cash or Mobile Money.</p>
              )}
            </div>
          )}

          <div className="border-t border-gray-100 pt-3 flex justify-between text-sm font-semibold">
            <span>Total</span>
            <span>GHC {grandTotal.toFixed(2)}</span>
          </div>

          <Button
            className="w-full"
            disabled={cart.length === 0 || !locationId || checkout.isPending || !isOnline}
            onClick={handleCheckout}
            title={!isOnline ? "You're offline — reconnect to complete this sale" : undefined}
          >
            <Receipt size={16} className="mr-2" />
            {!isOnline ? 'Offline' : checkout.isPending ? 'Processing...' : 'Complete Sale'}
          </Button>
        </div>
      </div>

      {/* Invoice Preview Modal */}
      {showInvoiceModal && (
        <Modal title="Invoice Preview" onClose={() => { setShowInvoiceModal(false) }}>
          <div className="space-y-4">
            <div className="rounded-lg border border-indigo-100 bg-indigo-50 p-3">
              <p className="text-xs font-semibold uppercase tracking-[0.15em] text-indigo-600">Invoice {invoiceNumber}</p>
              <p className="mt-1 text-sm text-indigo-900">Invoice {invoiceCount} of your issued invoices</p>
            </div>
            <div className="border border-gray-200 rounded-lg overflow-hidden">
              {invoiceUrl ? (
                <iframe
                  ref={iframeRef}
                  src={invoiceUrl}
                  className="w-full h-125"
                  title="Invoice Preview"
                  onLoad={() => setInvoiceFrameReady(true)}
                />
              ) : (
                <div className="flex h-125 items-center justify-center text-sm text-slate-500" role="status">
                  Preparing invoice PDF...
                </div>
              )}
            </div>
            <div className="flex flex-wrap items-center gap-2 border-t border-gray-100 pt-3">
              <Button className="min-w-35 flex-1" variant="outline" onClick={() => shareInvoice('whatsapp')} title="Share invoice details to WhatsApp">
                <MessageCircle size={16} className="mr-2 text-emerald-600" /> WhatsApp
              </Button>
              <Button className="min-w-30 flex-1" variant="outline" onClick={() => shareInvoice('email')} title="Share invoice details by email">
                <Mail size={16} className="mr-2 text-blue-600" /> Email
              </Button>
              <Button className="min-w-30 flex-1" variant="outline" onClick={() => shareInvoice('telegram')} title="Share invoice details on Telegram">
                <Send size={16} className="mr-2 text-sky-600" /> Telegram
              </Button>
              <Button className="min-w-30 flex-1" variant="outline" onClick={handleNativeShare} title="Share invoice">
                <Share2 size={16} className="mr-2" /> Share
              </Button>
            </div>
            <div className="flex justify-end gap-3">
              <Button variant="outline" onClick={downloadInvoicePdf} disabled={!invoiceUrl}>
                <Download size={16} className="mr-2" />
                Download PDF
              </Button>
              <Button variant="outline" onClick={() => { setShowInvoiceModal(false) }}>
                Close
              </Button>
              <Button onClick={handlePrint} disabled={!invoiceUrl || !invoiceFrameReady}>
                <Printer size={16} className="mr-2" />
                Print
              </Button>
            </div>
          </div>
        </Modal>
      )}
    </PageLayout>
  )
}