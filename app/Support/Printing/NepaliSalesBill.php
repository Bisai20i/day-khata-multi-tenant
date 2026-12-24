<?php

namespace App\Support\Printing;

use App\Models\CompanySetting;
use Illuminate\Support\Facades\Storage;

/**
 * The Nepali sales bill (company_settings.nepali_sales_bill_enabled): the same
 * blade views as the English PDF, with fixed labels translated, served as an
 * HTML page for the browser to print because dompdf cannot shape Devanagari.
 *
 * An instance is the views' `$tr` label translator; statutory headings stay
 * bilingual. The views pass already formatted figures and dates through
 * `$fig` (Devanagari digits) and units through `$unitName`. Identifiers that
 * get looked up or matched (invoice and chalani numbers, PAN/VAT, phone, HS
 * code) and user-typed text go through none of them and print as stored.
 */
class NepaliSalesBill
{
    /** @var array<string, string> */
    private const LABELS = [
        // Statutory headings and stamps: bilingual.
        'Tax Invoice' => 'कर बीजक / Tax Invoice',
        'TAX INVOICE' => 'कर बीजक / TAX INVOICE',
        'Abbreviated Tax Invoice' => 'संक्षिप्त कर बीजक / Abbreviated Tax Invoice',
        'ABBREVIATED TAX INVOICE' => 'संक्षिप्त कर बीजक / ABBREVIATED TAX INVOICE',
        'PAN Invoice' => 'प्यान बीजक / PAN Invoice',
        'INVOICE' => 'बीजक / INVOICE',
        'Estimate' => 'अनुमानित विवरण / Estimate',
        'ESTIMATE' => 'अनुमानित विवरण / ESTIMATE',
        'Not a Tax Invoice' => 'यो कर बीजक होइन / Not a Tax Invoice',
        'Original' => 'सक्कल / Original',
        'Copy of Original' => 'सक्कलको प्रतिलिपि / Copy of Original',
        'Cancelled' => 'रद्द / Cancelled',
        'CANCELLED' => 'रद्द / CANCELLED',
        'VAT Registered Persons Only' => 'मूल्य अभिवृद्धि करमा दर्ता भएका व्यक्तिका लागि मात्र / VAT Registered Persons Only',
        'Note:' => 'द्रष्टव्य / Note:',
        'This invoice shall not be issued for the sale of goods or services where the taxable value exceeds NPR 10,000.' => 'कर लाग्ने मूल्य रु. १०,००० भन्दा बढी भएको वस्तु वा सेवाको बिक्रीमा यो बीजक जारी गर्न पाइने छैन। / This invoice shall not be issued for the sale of goods or services where the taxable value exceeds NPR 10,000.',
        '(Computer generated invoice does not need signature)' => '(कम्प्युटरबाट तयार भएको बीजकमा हस्ताक्षर आवश्यक पर्दैन / Computer generated invoice does not need signature)',
        'Export sale - zero-rated (0% VAT)' => 'निकासी बिक्री - शून्य दर (०% मू.अ.कर) / Export sale - zero-rated (0% VAT)',

        // Field labels.
        'Buyer Details' => 'खरिदकर्ताको विवरण',
        'Invoice Details' => 'बीजकको विवरण',
        'Name' => 'नाम',
        'Address' => 'ठेगाना',
        'Customer' => 'ग्राहक',
        'Buyer PAN' => 'खरिदकर्ताको प्यान',
        'Branch' => 'शाखा',
        'Phone' => 'फोन',
        'PAN/VAT' => 'प्यान/भ्याट',
        'PAN No.' => 'प्यान नं.',
        "Taxpayer's PAN:" => 'करदाताको प्यान:',
        'Tax Registration No. (PAN/VAT)' => 'कर दर्ता नं. (प्यान/भ्याट)',
        'Tax Registration No. (PAN)' => 'कर दर्ता नं. (प्यान)',
        'Tax Reg. No. (PAN/VAT)' => 'कर दर्ता नं. (प्यान/भ्याट)',
        'Tax Reg. No. (PAN)' => 'कर दर्ता नं. (प्यान)',
        'Invoice Number' => 'बीजक नं.',
        'No' => 'नं.',
        'Date' => 'मिति',
        'Date (BS)' => 'मिति (वि.सं.)',
        'Date (AD)' => 'मिति (ई.सं.)',
        'AD' => 'ई.सं.',
        'Transaction Date' => 'कारोबार मिति',
        'Invoice Issue Date' => 'बीजक जारी मिति',
        'Fiscal Year' => 'आर्थिक वर्ष',
        'Chalani No.' => 'चलानी नं.',
        'Tax Rate' => 'कर दर',
        'S.N.' => 'क्र.सं.',
        'HS Code' => 'एच.एस. कोड',
        'Description of Goods/Services' => 'वस्तु वा सेवाको विवरण',
        'Description of Goods' => 'वस्तुको विवरण',
        'Description' => 'विवरण',
        'Item' => 'सामान',
        'Qty' => 'परिमाण',
        'Free' => 'निःशुल्क',
        'Rate (Rs.)' => 'दर (रु.)',
        'Total (Rs.)' => 'जम्मा (रु.)',
        'Rate' => 'दर',
        'Amt' => 'रकम',
        'Sub Total' => 'उप जम्मा',
        'Subtotal' => 'उप जम्मा',
        'Discount' => 'छुट',
        'Taxable' => 'कर लाग्ने',
        'Taxable Amount' => 'कर लाग्ने रकम',
        'Non-taxable' => 'कर नलाग्ने',
        'Non Taxable Amount' => 'कर नलाग्ने रकम',
        'VAT' => 'मू.अ.कर (VAT)',
        'Round Off' => 'राउन्ड अफ',
        'Grand Total' => 'कुल जम्मा',
        'Total' => 'जम्मा',
        'TDS Withheld' => 'कट्टी गरिएको टी.डी.एस.',
        'Net Receivable' => 'खुद प्राप्त गर्नुपर्ने',
        'Paid' => 'भुक्तानी',
        'Due' => 'बाँकी',
        'Payment' => 'भुक्तानी',
        'Payment Method :' => 'भुक्तानी विधि :',
        'Cash' => 'नगद',
        'Cheque' => 'चेक',
        'Credit' => 'उधारो',
        'Bank' => 'बैंक',
        'Partial' => 'आंशिक',
        'Bank/Digital' => 'बैंक/डिजिटल',
        'Bank Transfer' => 'बैंक ट्रान्सफर',
        'Bank transfer' => 'बैंक ट्रान्सफर',
        'Amount in Words :' => 'अक्षरेपी :',
        'Narration :' => 'कैफियत :',
        '(Authorized Signature)' => '(अधिकृत हस्ताक्षर)',
        "(Seller's Signature)" => '(बिक्रेताको हस्ताक्षर)',
        'Cancelled on' => 'रद्द मिति',
    ];

    /**
     * Common units, matched on the whole name in lower case, less a trailing dot. Units are the
     * tenant's own data, so anything else prints exactly as typed.
     *
     * @var array<string, string>
     */
    private const UNITS = [
        'pc' => 'पिस',
        'pcs' => 'पिस',
        'piece' => 'पिस',
        'pieces' => 'पिस',
        'kg' => 'के.जी.',
        'kgs' => 'के.जी.',
        'kilogram' => 'के.जी.',
        'gm' => 'ग्राम',
        'gms' => 'ग्राम',
        'gram' => 'ग्राम',
        'grams' => 'ग्राम',
        'ltr' => 'लिटर',
        'ltrs' => 'लिटर',
        'litre' => 'लिटर',
        'litres' => 'लिटर',
        'liter' => 'लिटर',
        'liters' => 'लिटर',
        'ml' => 'मि.लि.',
        'mtr' => 'मिटर',
        'meter' => 'मिटर',
        'meters' => 'मिटर',
        'metre' => 'मिटर',
        'metres' => 'मिटर',
        'box' => 'बक्स',
        'boxes' => 'बक्स',
        'dozen' => 'दर्जन',
        'packet' => 'प्याकेट',
        'packets' => 'प्याकेट',
        'pkt' => 'प्याकेट',
        'bottle' => 'बोतल',
        'bottles' => 'बोतल',
        'set' => 'सेट',
        'sets' => 'सेट',
        'pair' => 'जोडी',
        'pairs' => 'जोडी',
    ];

    private const DIGITS = [
        '0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४',
        '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९',
    ];

    public function __invoke(string $label): string
    {
        return self::LABELS[$label] ?? $label;
    }

    /**
     * An already formatted figure or date in Devanagari digits. Display only:
     * a character swap, never arithmetic. A value with letters in it, such as a
     * fiscal year someone named "FY1", is a typed name and stays as it is.
     */
    public function figure(string|int $figure): string
    {
        return preg_match('/\p{L}/u', (string) $figure) === 1 ? (string) $figure : strtr((string) $figure, self::DIGITS);
    }

    public function unitName(?string $unit): string
    {
        return self::UNITS[rtrim(mb_strtolower(trim((string) $unit)), '.')] ?? (string) $unit;
    }

    /**
     * Extra view data for a Nepali render. The browser cannot load the logo
     * from the filesystem path dompdf uses, so it is inlined as a data URI
     * (allowed by the CSP's `img-src data:`).
     *
     * @return array{tr: self, fig: \Closure, unitName: \Closure, logoSrc: string}
     */
    public function viewData(CompanySetting $company): array
    {
        $disk = Storage::disk('public');
        $logo = $company->logo_path && $disk->exists($company->logo_path)
            ? 'data:'.$disk->mimeType($company->logo_path).';base64,'.base64_encode($disk->get($company->logo_path))
            : '';

        return [
            'tr' => $this,
            'fig' => $this->figure(...),
            'unitName' => $this->unitName(...),
            'logoSrc' => $logo,
        ];
    }
}
