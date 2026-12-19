<?php
/**
 * CancelInvoice - custom WHMCS API action used by the WHMCS MCP `cancel_invoice` tool.
 *
 * WHMCS 9 refuses UpdateInvoice status=Cancelled with "Cannot change invoice status to
 * Cancelled without appropriate billing records. A billing adjustment set is required".
 * The admin "Mark Cancelled" button creates that billing adjustment (a credit note for the
 * balance) through WHMCS\Billing\BillingAdjustmentFactory::cancelInvoice(). This action
 * calls the same method, so the result matches cancelling the invoice in the admin area.
 *
 * Install: copy to <whmcs-root>/includes/api/cancelinvoice.php, then grant the
 * `CancelInvoice` permission to the API role used by the MCP server.
 *
 * Only Unpaid or Collections invoices with no payments recorded are cancelled. Paid or partly paid
 * invoices need a refund, which stays in the admin area. All changes run in one database
 * transaction: if the invoice does not end up Cancelled, nothing is saved.
 *
 * Parameters:
 *   invoiceid  Internal invoice id (required)
 *   note       Optional reason, appended to the invoice's admin notes
 */

use WHMCS\Billing\BillingAdjustmentFactory;
use WHMCS\Billing\Invoice;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

$invoiceIdInput = App::getFromRequest('invoiceid');
$note = trim((string) App::getFromRequest('note'));

if ($invoiceIdInput === '' || $invoiceIdInput === null || !ctype_digit((string) $invoiceIdInput)) {
    $apiresults = ['result' => 'error', 'message' => 'invoiceid is required and must be a whole number'];
    return;
}
if (strlen($note) > 1000) {
    $apiresults = ['result' => 'error', 'message' => 'note must be 1000 characters or fewer'];
    return;
}

$invoiceId = (int) $invoiceIdInput;
$invoice = Invoice::find($invoiceId);
if (!$invoice) {
    $apiresults = ['result' => 'error', 'message' => 'Invoice ID Not Found'];
    return;
}

$status = (string) $invoice->status;
if ($status === Invoice::STATUS_CANCELLED) {
    $apiresults = [
        'result' => 'success',
        'invoiceid' => $invoiceId,
        'status' => $status,
        'alreadycancelled' => true,
    ];
    return;
}
// Keep in step with CANCELLABLE_STATUSES in src/tools.ts.
if (!in_array($status, ['Unpaid', 'Collections'], true)) {
    $apiresults = [
        'result' => 'error',
        'message' => "Invoice is {$status}. Only Unpaid or Collections invoices can be cancelled here; " .
            'refund paid invoices and delete or publish drafts in the admin area.',
    ];
    return;
}

$paid = (float) Capsule::table('tblaccounts')
    ->where('invoiceid', $invoiceId)
    ->sum(Capsule::raw('amountin - amountout'));
if ($paid > 0.004) {
    $apiresults = [
        'result' => 'error',
        'message' => sprintf(
            'Invoice has %.2f in payments recorded. Refund those in the admin area before cancelling.',
            $paid
        ),
    ];
    return;
}

$connection = Capsule::connection();
$connection->beginTransaction();
try {
    $records = (new BillingAdjustmentFactory())->cancelInvoice($invoice);

    $fresh = Invoice::find($invoiceId);
    if ((string) $fresh->status !== Invoice::STATUS_CANCELLED) {
        // cancelInvoice() created the billing adjustment; set the status the
        // same way the admin area does if it did not already.
        $fresh->setStatusCancelled();
        $fresh->save();
        $fresh = Invoice::find($invoiceId);
    }
    if ((string) $fresh->status !== Invoice::STATUS_CANCELLED) {
        throw new RuntimeException('WHMCS did not mark the invoice Cancelled');
    }

    if ($note !== '') {
        $stamp = date('Y-m-d');
        $fresh->notes = trim($fresh->notes . "\n[{$stamp}] Cancelled via API: {$note}");
        $fresh->save();
    }

    $billingRecords = [];
    foreach ($records as $record) {
        $billingRecords[] = [
            'type' => (new ReflectionClass($record))->getShortName(),
            'id' => isset($record->id) ? (int) $record->id : null,
        ];
    }

    $connection->commit();
} catch (Throwable $e) {
    $connection->rollBack();
    $apiresults = ['result' => 'error', 'message' => 'Cancel failed, nothing was changed: ' . $e->getMessage()];
    return;
}

logActivity("Invoice Cancelled via API - Invoice ID: {$invoiceId}", (int) $fresh->userid);

$apiresults = [
    'result' => 'success',
    'invoiceid' => $invoiceId,
    'invoicenum' => (string) $fresh->invoicenum,
    'previousstatus' => $status,
    'status' => (string) $fresh->status,
    'billingrecords' => $billingRecords,
];
