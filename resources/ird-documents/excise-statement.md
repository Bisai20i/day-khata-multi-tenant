# Statement on Excise, Health Service Tax and ESF

**Applicant:** {{APPLICANT_NAME}} (PAN {{APPLICANT_PAN}})
**Software:** {{SOFTWARE_NAME}}, version {{SOFTWARE_VERSION}}

## 1. Statement

{{SOFTWARE_NAME}} does **not** support taxpayers who must charge or account for:

- excise duty,
- health service tax (HST), or
- the education service fee (ESF).

The software has no fields for excisable amounts, excise duty, health service tax or the
education service fee on invoices, credit notes, registers or reports, and it does not
calculate them. Businesses liable to any of these taxes must not use this software for
their invoicing.

The software calculates and reports Value Added Tax (VAT) only, together with taxable,
non-taxable (exempt) and export sales.

## 2. Effect on IRD (CBMS) reporting

The CBMS API requires the excise, health service tax and ESF fields on every invoice
(`/api/bill`) and credit note (`/api/billreturn`). The software always sends these fields with
the value zero:

| CBMS field | Value sent |
| --- | --- |
| `excisable_amount` | 0.00 |
| `excise` | 0.00 |
| `taxable_sales_hst` | 0.00 |
| `hst` | 0.00 |
| `amount_for_esf` | 0.00 |
| `esf` | 0.00 |

The VAT fields (`total_sales`, `taxable_sales_vat`, `vat`, `export_sales`,
`tax_exempted_sales`) are filled from the invoice or credit note itself.

## 3. Declaration

We confirm that the software will not be offered to taxpayers registered for excise, health
service tax or the education service fee until support for them is built, tested and
approved by the Inland Revenue Department.

| Name | Designation | Signature | Date |
| --- | --- | --- | --- |
| {{APPLICANT_CONTACT_PERSON}} | | | |
