import { useQuery } from '@tanstack/react-query'
import { api } from '../lib/apiClient'

export interface ProfitLossReport {
  revenue: number
  refunds: number
  netRevenue: number
  cogs: number
  grossProfit: number
  grossMargin: number
  totalExpenses: number
  netProfit: number
  netMargin: number
  expensesByCategory: { category: string; total: number }[]
}

interface ProfitLossResponse {
  grossSales?: number | string | null
  totalRefunds?: number | string | null
  netSales?: number | string | null
  cogs?: number | string | null
  grossProfit?: number | string | null
  grossMargin?: number | string | null
  totalExpenses?: number | string | null
  netProfit?: number | string | null
  netMargin?: number | string | null
  expensesByCategory?: { category: string; total: number | string }[] | null
}

export function useProfitLoss() {
  return useQuery({
    queryKey: ['profit_loss'],
    queryFn: async (): Promise<ProfitLossReport> => {
      const data = await api.get<ProfitLossResponse>('/financials/profit-loss')
      return {
        revenue: Number(data.grossSales ?? 0),
        refunds: Number(data.totalRefunds ?? 0),
        netRevenue: Number(data.netSales ?? 0),
        cogs: Number(data.cogs ?? 0),
        grossProfit: Number(data.grossProfit ?? 0),
        grossMargin: Number(data.grossMargin ?? 0),
        totalExpenses: Number(data.totalExpenses ?? 0),
        netProfit: Number(data.netProfit ?? 0),
        netMargin: Number(data.netMargin ?? 0),
        expensesByCategory: (data.expensesByCategory || []).map((e) => ({
          category: e.category,
          total: Number(e.total || 0),
        })),
      }
    },
  })
}