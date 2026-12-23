import {
    BookOpen,
    Boxes,
    Calculator,
    Factory,
    GitCompareArrows,
    Receipt,
    ShoppingBag,
    TrendingUp,
    Users,
} from '@lucide/vue';
import { pluralizeLabel } from '@/composables/useBranchLabel';

/**
 * Single source of truth for every report, grouped the way the Reports hub
 * page shows them. The hub page and the Ctrl+K command palette both read this
 * list, so a report is registered in one place. (The sidebar deliberately
 * links only the hub plus a few favourites - see nav-items.js.)
 *
 * Each item carries the same `permission` key as the route that serves it, so
 * `filterNavByPermission` hides reports the user cannot open. That only hides
 * links: the server `can:` middleware is the authority.
 *
 * `branchLabel` is what the company calls a branch (the shared `branchLabel`
 * prop, "Branch" by default), used in the branch reports' names.
 *
 * @param {{ branchLabel?: string, isMultiBranch?: boolean }} [options] `isMultiBranch` hides the branch card for a company with one active branch
 * @returns {Array<{ label: string, description: string, icon: object, items: Array<{ label: string, description: string, href: string, permission: string }> }>}
 */
export function reportCategories({ branchLabel = 'Branch', isMultiBranch = true } = {}) {
    const branchWord = branchLabel || 'Branch';
    const branchLower = branchWord.toLowerCase();

    const categories = [
        {
            label: 'Accounts',
            description: 'Ledgers, statements and day-to-day books.',
            icon: Calculator,
            items: [
                { label: 'Ledger', description: 'Every transaction of one account, with running balance.', href: '/reports/ledger', permission: 'account_ledger.view' },
                { label: 'Day Book', description: 'All vouchers posted on a day or date range.', href: '/reports/day-book', permission: 'day_book.view' },
                { label: 'Cash Book', description: 'Cash receipts, payments and balance.', href: '/reports/cash-book', permission: 'cash_bank_book.view' },
                { label: 'Bank Book', description: 'Bank receipts, payments and balance.', href: '/reports/bank-book', permission: 'cash_bank_book.view' },
                { label: 'Cancelled Documents', description: 'Every cancelled sale, purchase and return, with the reason.', href: '/reports/cancelled-documents', permission: 'cancelled_documents.view' },
                { label: 'Corrected / Credit-Noted Invoices', description: 'Invoices corrected or cancelled by credit note, with the replacement invoice.', href: '/reports/corrected-invoices', permission: 'cancelled_documents.view' },
                { label: 'Trial Balance', description: 'Debit and credit totals of every account.', href: '/reports/trial-balance', permission: 'financial_statements.view' },
                { label: 'Income Statement', description: 'Profit and loss for the period.', href: '/reports/income-statement', permission: 'financial_statements.view' },
                { label: 'Balance Sheet', description: 'Assets, liabilities and equity at a date.', href: '/reports/balance-sheet', permission: 'financial_statements.view' },
            ],
        },
        {
            label: 'Receivables & Payables',
            description: 'Who owes you and whom you owe.',
            icon: BookOpen,
            items: [
                { label: 'Debtors', description: 'Customers with outstanding balances.', href: '/reports/debtors', permission: 'receivables_reports.view' },
                { label: 'Aged Receivables', description: 'Customer dues bucketed by age.', href: '/reports/aged-receivables', permission: 'receivables_reports.view' },
                { label: 'Creditors', description: 'Suppliers you have outstanding balances with.', href: '/reports/creditors', permission: 'payables_reports.view' },
                { label: 'Aged Payables', description: 'Supplier dues bucketed by age.', href: '/reports/aged-payables', permission: 'payables_reports.view' },
            ],
        },
        {
            label: 'Sales',
            description: 'What you sold, to whom and in which category.',
            icon: TrendingUp,
            items: [
                { label: 'Sales Register', description: 'Every sale in the period.', href: '/reports/sales-register', permission: 'sales_reports.view' },
                { label: 'Sales Ledger', description: 'Every sales bill with its items, quantity, rate, VAT and discount.', href: '/reports/sales-ledger', permission: 'sales_reports.view' },
                { label: 'Item-wise Sales', description: 'Quantity and value sold per item.', href: '/reports/item-wise-sales', permission: 'sales_reports.view' },
                { label: 'Customer-wise Sales', description: 'Sales, returns, receipts and dues per customer.', href: '/reports/party-wise-sales', permission: 'sales_reports.view' },
                { label: 'Sales by Category', description: 'Sales grouped by item category.', href: '/reports/sales-by-category', permission: 'sales_reports.view' },
                { label: 'Sales With Note', description: 'Sales that carry a note.', href: '/reports/sales-with-note', permission: 'sales_reports.view' },
            ],
        },
        {
            label: 'Purchases',
            description: 'What you bought, from whom and in which category.',
            icon: ShoppingBag,
            items: [
                { label: 'Purchase Register', description: 'Every purchase in the period.', href: '/reports/purchase-register', permission: 'purchase_reports.view' },
                { label: 'Purchase Ledger', description: 'Every purchase bill with its items, quantity, rate, VAT and discount.', href: '/reports/purchase-ledger', permission: 'purchase_reports.view' },
                { label: 'Item-wise Purchase', description: 'Quantity and value bought per item.', href: '/reports/item-wise-purchase', permission: 'purchase_reports.view' },
                { label: 'Supplier-wise Purchase', description: 'Purchases, returns, payments and dues per supplier.', href: '/reports/party-wise-purchase', permission: 'purchase_reports.view' },
                { label: 'Purchase by Category', description: 'Purchases grouped by item category.', href: '/reports/purchase-by-category', permission: 'purchase_reports.view' },
            ],
        },
        {
            label: 'VAT & Tax',
            description: 'Books and summaries for tax filing.',
            icon: Receipt,
            items: [
                { label: 'VAT Summary', description: 'Output and input VAT for the period.', href: '/reports/vat-summary', permission: 'tax_reports.view' },
                { label: 'Unified VAT Register', description: 'Sales, purchases and their returns in one list.', href: '/reports/vat-register', permission: 'tax_reports.view' },
                { label: 'Sales VAT Book', description: 'Sales invoices in the statutory VAT format.', href: '/reports/sales-vat-book', permission: 'tax_reports.view' },
                { label: 'ABIT Day-wise Summary', description: 'Abbreviated tax invoices added up day by day, with the bill number range.', href: '/reports/abbreviated-sales-summary', permission: 'tax_reports.view' },
                { label: 'Schedule 5 Master Bills', description: 'Every issued invoice and credit note with print and IRD sync status.', href: '/reports/schedule-5', permission: 'tax_reports.view' },
                { label: 'Purchase VAT Book', description: 'Purchase bills in the statutory VAT format.', href: '/reports/purchase-vat-book', permission: 'tax_reports.view' },
                { label: 'Sales Return Register', description: 'Credit notes issued to customers.', href: '/reports/sales-return-register', permission: 'sales_reports.view' },
                { label: 'Purchase Return Register', description: 'Debit notes issued to suppliers.', href: '/reports/purchase-return-register', permission: 'purchase_reports.view' },
                { label: 'TDS Report', description: 'Tax deducted at source.', href: '/reports/tds', permission: 'tax_reports.view' },
            ],
        },
        {
            label: 'Stock',
            description: 'What you hold, what it is worth and how it moves.',
            icon: Boxes,
            items: [
                { label: 'Stock Summary', description: 'Quantity on hand per item and store.', href: '/reports/stock-summary', permission: 'stock_reports.view' },
                { label: 'Item-wise Ledger', description: 'Stock movement history and running balance for a single item.', href: '/reports/item-ledger', permission: 'stock_reports.view' },
                { label: 'Stock Valuation', description: 'Closing stock value at cost.', href: '/reports/stock-valuation', permission: 'stock_valuation.view' },
                { label: 'Stock with Potential Profit', description: 'Stock at cost and at selling rate, with the profit it would make.', href: '/reports/stock-potential-profit', permission: 'stock_valuation.view' },
                { label: 'Stock Ageing', description: 'How long stock has been sitting.', href: '/reports/stock-ageing', permission: 'stock_ageing.view' },
                { label: 'Stock Movement Register', description: 'Every stock in and out, with the document behind it.', href: '/reports/stock-movement-register', permission: 'stock_reports.view' },
                { label: 'Stock by Category', description: 'Stock grouped by item category.', href: '/reports/stock-by-category', permission: 'stock_reports.view' },
                { label: 'Stock by Brand', description: 'Stock grouped by brand.', href: '/reports/stock-by-brand', permission: 'stock_reports.view' },
                { label: 'Damage & Lost Stock', description: 'Stock written off as damaged or lost.', href: '/reports/damage-lost-stock', permission: 'stock_reports.view' },
            ],
        },
        {
            label: 'Manufacturing',
            description: 'Production stock, cost of goods made and sold, reconciliation.',
            icon: Factory,
            items: [
                { label: 'Manufacturing Stock Ledger', description: 'Raw material, WIP and finished-goods movements.', href: '/reports/manufacturing/stock-ledger', permission: 'manufacturing_reports.view' },
                { label: 'Inventory Schedule', description: 'Opening, additions and closing by stock class.', href: '/reports/manufacturing/inventory-schedule', permission: 'manufacturing_reports.view' },
                { label: 'COGM & COGS Schedule', description: 'Cost of goods manufactured and sold.', href: '/reports/manufacturing/cogs-schedule', permission: 'manufacturing_reports.view' },
                { label: 'Inventory Reconciliation', description: 'Stock records against the ledger.', href: '/reports/manufacturing/reconciliation', permission: 'manufacturing_reports.view' },
            ],
        },
        {
            // branches.report is only granted while the branches module is on;
            // callers also pass isMultiBranch so a one-branch company never sees it.
            label: `${branchWord} reports`,
            description: `Management figures per ${branchLower}.`,
            icon: GitCompareArrows,
            items: [
                {
                    label: `${branchWord} Comparison`,
                    description: `Sales, purchases, gross and net profit side by side for each ${branchLower}.`,
                    href: '/reports/branch-comparison',
                    permission: 'branches.report',
                },
                {
                    label: `Inter-${branchLower} Balances`,
                    description: `Who owes whom between ${pluralizeLabel(branchLower)}, goods in transit, and whether both sides agree.`,
                    href: '/reports/inter-branch-balances',
                    permission: 'branches.report',
                },
            ],
        },
        {
            label: 'HR',
            description: 'Payroll paid, and what is owed to or by staff.',
            icon: Users,
            items: [
                { label: 'Payroll Register', description: 'Salary, bonus and allowance paid per staff, with paid and unpaid.', href: '/hr/reports/payroll-register', permission: 'hr_reports.view' },
                { label: 'Staff Balances', description: 'Salary payable and advances receivable per staff, reconciled to the ledger.', href: '/hr/reports/staff-balances', permission: 'hr_reports.view' },
            ],
        },
    ];

    return isMultiBranch ? categories : categories.filter((category) => category.label !== `${branchWord} reports`);
}

/**
 * Every distinct permission key a report is gated by - the sidebar's "All
 * reports" link is shown when the user holds any one of them.
 *
 * `isMultiBranch` defaults to true because lib/nav-items.js builds its static
 * sidebar tree once, before any page props exist, and must keep the hub
 * reachable for a `branches.report` holder in a multi-branch company. A
 * caller that knows the company (the shared `branch.isMulti` prop) passes
 * it, so a Main-only company's `branches.report` holder is not offered a
 * hub that would list nothing (BR22).
 *
 * @param {{ isMultiBranch?: boolean }} [options]
 * @returns {string[]}
 */
export function reportPermissions({ isMultiBranch = true } = {}) {
    return [...new Set(reportCategories({ isMultiBranch }).flatMap((category) => category.items.map((item) => item.permission)))];
}
