<?php

namespace App\Enums;

/**
 * Every case here is its own gapless per-fiscal-year numbering sequence (see
 * App\Models\VoucherSequence): the voucher number a case hands out is the
 * number printed on the document it backs, so two documents that must be
 * numbered independently by law - or that must never steal a number from one
 * another - need two cases, not one.
 *
 * Sale/SaleAbbreviated/SalePan are three independent sequences because Nepali
 * VAT law distinguishes an "abbreviated tax invoice" (small retail bills) from
 * a full tax invoice - two separate legally-numbered sequences, not a cosmetic
 * difference - and because a PAN bill carries no VAT at all and prints its own
 * prefix. Sharing one sequence between them printed a different prefix on the
 * same underlying number, so each printed series showed gaps (audit P0-15).
 * See day-khata-multi-tenant mem.md's Sales module section for the full
 * research this was built from.
 *
 * SaleAmendment backs the replacement voucher Sale::amend() posts when a
 * posted bill is edited: the edited bill keeps the invoice number it already
 * carries, so reposting under Sale/SaleAbbreviated/SalePan would claim a
 * fresh invoice number no bill ever prints and leave a hole in that series
 * (C7, P0-15). It is its own gapless series rather than Journal so the
 * voucher still reads as a sale everywhere a report classifies by type (the
 * combined-party summary counts it as a sale) and is never mistaken for a
 * standalone manual journal: it is owned by its Sale, superseded (reversed)
 * by the next edit or cancelled with the Sale, and never cancelled manually
 * (it is deliberately absent from manuallyCancellableTypes()).
 *
 * PurchaseAmendment is the purchase-side twin: the replacement voucher
 * Purchase::amend() posts when a posted purchase bill is edited. The bill
 * keeps its purchase_number, so reposting under Purchase would claim a fresh
 * PU- number and leave a hole in that series. Its own gapless series, read
 * as a purchase wherever a report classifies by type, owned by its Purchase
 * (superseded by the next edit or cancelled with the Purchase) and never
 * cancelled manually (deliberately absent from manuallyCancellableTypes()
 * and cashBankTypes()).
 *
 * Reversal is the single series every cancellation reversal posts into, for
 * the same reason: a cancelled bill used to mirror itself as a SaleReturn (and
 * a cancelled return as a Sale), which burned a real credit-note or invoice
 * number on a document that never existed. A reversal now consumes only a
 * Reversal number, so no customer-facing series ever gains a hole.
 *
 * CashReceipt/CashPayment/BankReceipt/BankPayment/Contra (T14, accounting
 * parity) are the plain cash/bank vouchers a bookkeeper posts for money that
 * moved with no invoice behind it (bank interest, a cash deposit into the
 * bank, an owner's cash injection, a inter-account transfer). Each gets its
 * own gapless series - lumping them into the generic Journal series would
 * make "how many cash receipts did we post this year" impossible to answer
 * without reading every voucher's lines, and a Nepali bookkeeper expects the
 * cash and bank books to number their own vouchers independently of the
 * journal proper. They have no dedicated owning model (see
 * JournalVoucher::postCashBank()): the voucher IS the record, the same as a
 * manually posted Journal voucher, so both are cancelled through
 * JournalVoucher::cancel() (see VoucherType::manuallyCancellableTypes()).
 *
 * MaterialIssue, Production and InventoryCost back the perpetual
 * manufacturing postings (issue notes; direct costs, completions, material
 * returns and abandon; stand-alone valued inventory postings) and are
 * cancelled from their owning records, never manually. ProductionEntry is a
 * header-only number series for production entries: no voucher ever
 * carries it.
 *
 * Payroll, SalaryPayment and StaffAdvance back the HR module: a posted
 * payroll run (expense to Salary Payable), a salary payment (Salary Payable
 * to cash/bank) and a staff advance (Staff Advances Receivable to cash/bank).
 * Each is cancelled from its owning HR record, never manually.
 *
 * BranchStockTransfer (plan 12, BR17; posted from BR18) backs the vouchers a
 * stock transfer between two branches posts: Stock Transferred to Branches
 * in the sender, Stock Received from Branches in the receiver, and the
 * Inter-Branch Clearing lines between them (App\Support\Branches\
 * BranchAccounts). Its own gapless series, so a transfer never consumes a
 * journal number. Posted and cancelled only from the owning stock transfer,
 * never manually, and never offered as a type to create by hand.
 */
enum VoucherType: string
{
    case OpeningBalance = 'opening_balance';
    case Journal = 'journal';
    case ClosingEntry = 'closing_entry';
    case RollForwardAdjustment = 'roll_forward_adjustment';
    case Reversal = 'reversal';
    case Sale = 'sale';
    case SaleAbbreviated = 'sale_abbreviated';
    case SalePan = 'sale_pan';
    case SaleAmendment = 'sale_amendment';
    case SaleReturn = 'sale_return';
    case Purchase = 'purchase';
    case PurchaseAmendment = 'purchase_amendment';
    case PurchaseReturn = 'purchase_return';
    case CapitalPurchase = 'capital_purchase';
    case CapitalSale = 'capital_sale';
    case FixedAssetPurchase = 'fixed_asset_purchase';
    case Depreciation = 'depreciation';
    case AssetDisposal = 'asset_disposal';
    case Receipt = 'receipt';
    case Payment = 'payment';
    case CashReceipt = 'cash_receipt';
    case CashPayment = 'cash_payment';
    case BankReceipt = 'bank_receipt';
    case BankPayment = 'bank_payment';
    case Contra = 'contra';
    case MaterialIssue = 'material_issue';
    case Production = 'production';
    case ProductionEntry = 'production_entry';
    case InventoryCost = 'inventory_cost';
    case Payroll = 'payroll';
    case SalaryPayment = 'salary_payment';
    case StaffAdvance = 'staff_advance';
    case BranchStockTransfer = 'branch_stock_transfer';

    /**
     * The five plain cash/bank voucher types (T14): each is a two-(or-more)
     * line voucher with one leg fixed to a cash or bank account, posted
     * through JournalVoucher::postCashBank() rather than through a module's
     * own post() method.
     *
     * @return list<self>
     */
    public static function cashBankTypes(): array
    {
        return [self::CashReceipt, self::CashPayment, self::BankReceipt, self::BankPayment, self::Contra];
    }

    /**
     * Every type whose voucher row IS its own record, with no separate
     * module table (Sale, Purchase, Receipt, ...) owning it - so it is the
     * only type JournalVoucher::cancel() (the generic "cancel a journal
     * voucher" action) is allowed to touch. Every other case is cancelled
     * from its own owning record instead (CONTRACTS C5).
     *
     * @return list<self>
     */
    public static function manuallyCancellableTypes(): array
    {
        return [self::Journal, ...self::cashBankTypes()];
    }
}
