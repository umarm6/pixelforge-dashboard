<?php

namespace App\Http\Controllers;

use App\Actions\Credits\PurchaseCredits;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CreditPurchaseController extends Controller
{
    public function __invoke(Request $request, PurchaseCredits $purchase): RedirectResponse
    {
        $purchase->handle($request->user());

        return back()->with('success', 'Added '.Money::format(PurchaseCredits::PACKAGE_NANO).' of credits (demo, no payment taken).');
    }
}
