"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import ThankYouClient from "@/components/thank-you/ThankYouClient";
import { readPaymentResultSession, savePaymentResultSession } from "@/lib/paymentResultSession";

type Props = {
  orderNo?: string | null;
  orderId?: number | null;
  paymentMethod?: string | null;
};

export default function PaymentResultClient({ orderNo, orderId, paymentMethod }: Props) {
  const [resolved, setResolved] = useState<{
    orderNo: string | null;
    orderId: number | null;
    paymentMethod: string | null;
    ready: boolean;
  }>(() => ({
    orderNo: orderNo ?? null,
    orderId: orderId && orderId > 0 ? orderId : null,
    paymentMethod: paymentMethod ?? null,
    ready: Boolean(orderNo || (orderId && orderId > 0)),
  }));

  useEffect(() => {
    const fromUrl = {
      order_no: orderNo ?? null,
      order_id: orderId && orderId > 0 ? orderId : null,
      payment_method: paymentMethod ?? null,
    };

    if (fromUrl.order_no || fromUrl.order_id) {
      savePaymentResultSession(fromUrl);
      setResolved({
        orderNo: fromUrl.order_no,
        orderId: fromUrl.order_id,
        paymentMethod: fromUrl.payment_method,
        ready: true,
      });
      return;
    }

    const stored = readPaymentResultSession();
    if (stored?.order_no || (stored?.order_id && stored.order_id > 0)) {
      setResolved({
        orderNo: stored.order_no ?? null,
        orderId: stored.order_id && stored.order_id > 0 ? stored.order_id : null,
        paymentMethod: stored.payment_method ?? null,
        ready: true,
      });
      return;
    }

    setResolved({
      orderNo: null,
      orderId: null,
      paymentMethod: null,
      ready: true,
    });
  }, [orderId, orderNo, paymentMethod]);

  if (!resolved.ready) {
    return (
      <main className="mx-auto max-w-xl px-4 py-16 text-center text-[var(--foreground)]">
        <p className="text-sm text-[var(--foreground)]/70">Loading payment details…</p>
      </main>
    );
  }

  if (!resolved.orderNo && !resolved.orderId) {
    return (
      <main className="mx-auto max-w-xl px-4 py-16 text-center text-[var(--foreground)]">
        <h1 className="text-2xl font-semibold">Payment page expired</h1>
        <p className="mt-3 text-sm text-[var(--foreground)]/80">
          We could not find your booking details after reload. Open this page again from your booking confirmation, or check Account → Bookings to upload your deposit slip.
        </p>
        <div className="mt-6 flex flex-col items-center gap-3 sm:flex-row sm:justify-center">
          <Link href="/account/bookings" className="rounded-md bg-[var(--accent)] px-4 py-2 text-sm font-semibold text-white">
            View my bookings
          </Link>
          <Link href="/" className="rounded-md border border-[var(--card-border)] px-4 py-2 text-sm font-semibold">
            Back to home
          </Link>
        </div>
      </main>
    );
  }

  return (
    <ThankYouClient
      orderNo={resolved.orderNo}
      orderId={resolved.orderId}
      paymentMethod={resolved.paymentMethod}
    />
  );
}
