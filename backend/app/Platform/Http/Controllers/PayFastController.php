<?php

namespace App\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Billing\Billing;
use App\Platform\Billing\PayFast;
use App\Platform\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Central site: the "Pay now" link from emails, and PayFast's payment notifications. */
class PayFastController extends Controller
{
    /** GET /platform/pay/{invoice} (signed link) — sends the agency straight to PayFast. */
    public function pay(Invoice $invoice, Billing $billing)
    {
        if ($invoice->status !== 'open') {
            return response()->view('platform.notice', ['title' => 'Already paid', 'message' => 'Invoice '.$invoice->number.' is paid. Thank you!']);
        }
        $form = $billing->checkoutFor($invoice->tenant, $invoice);

        return response()->view('platform.pay', ['form' => $form, 'invoice' => $invoice]);
    }

    /** POST /platform/payfast/itn — PayFast tells us how a payment went. Always answers 200 so PayFast stops retrying. */
    public function itn(Request $request, PayFast $payfast, Billing $billing)
    {
        $post = $request->post(); // keep PayFast's field order for the signature
        if ($why = $payfast->invalidItn($post, $request->ip())) {
            Log::warning('PayFast ITN rejected: '.$why, ['m_payment_id' => $post['m_payment_id'] ?? null]);

            return response('Rejected', 400);
        }
        $result = $billing->itn($post);
        Log::info('PayFast ITN '.($post['m_payment_id'] ?? '?').': '.$result);

        return response('OK');
    }
}
