"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import Image from "next/image";
import Link from "next/link";
import { lookupBookingOrder, lookupPublicOrder, payPublicOrder, uploadBookingOrderSlip, uploadPublicOrderSlip, type BookingOrderLookupResponse } from "@/lib/apiClient";
import { bankQrImageStandardClass, BANK_QR_IMAGE_HEIGHT, BANK_QR_IMAGE_WIDTH } from "@/lib/bankQrImage";
import SlipUploadSuccessModal from "@/components/orders/SlipUploadSuccessModal";
import { normalizePaymentSlipFile, PAYMENT_SLIP_ACCEPT, PAYMENT_SLIP_HINT } from "@/lib/normalizePaymentSlipFile";
import { savePaymentResultSession } from "@/lib/paymentResultSession";
import { formatBookingDateTime } from "@/lib/bookingTime";

type Props = {
  orderNo?: string | null;
  orderId?: number | null;
  paymentMethod?: string | null;
};

function paymentMethodLabel(method?: string | null, provider?: string | null) {
  const normalized = String(method ?? "").toLowerCase();
  if (normalized.startsWith("billplz_") || String(provider ?? "").toLowerCase().includes("billplz")) {
    if (normalized.includes("credit_card") || normalized.includes("card")) return "Credit Card (Billplz)";
    if (normalized.includes("online_banking") || normalized.includes("fpx")) return "Online Banking (Billplz)";
    return "Billplz";
  }
  if (normalized === "manual_transfer") return "Manual Transfer";
  if (normalized === "customer_balance") return "Customer Balance";
  if (normalized === "no_payment_required") return "No payment required";
  return method || provider || "—";
}

export default function ThankYouClient({ orderNo, orderId, paymentMethod }: Props) {
  const [order, setOrder] = useState<BookingOrderLookupResponse | null>(null);
  const [lookupSource, setLookupSource] = useState<"booking" | "order">("booking");
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [isDetailsOpen, setIsDetailsOpen] = useState(false);
  const [previewPhoto, setPreviewPhoto] = useState<{ url: string; alt: string } | null>(null);
  const [isSuccessModalOpen, setIsSuccessModalOpen] = useState(false);
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [note, setNote] = useState("");
  const [previewUrl, setPreviewUrl] = useState<string | null>(null);
  const [isUploading, setIsUploading] = useState(false);
  const [isContinuingPayment, setIsContinuingPayment] = useState(false);
  const [uploadMessage, setUploadMessage] = useState<string | null>(null);
  const [uploadError, setUploadError] = useState<string | null>(null);

  const loadOrder = useCallback(async () => {
    setIsLoading(true);
    setError(null);
    try {
      let data: BookingOrderLookupResponse;
      const looksLikeShopOrderNo = Boolean(orderNo && /^ORD/i.test(orderNo));
      try {
        if (looksLikeShopOrderNo) {
          data = await lookupPublicOrder(orderNo, orderId ?? undefined);
          setLookupSource("order");
        } else {
          data = await lookupBookingOrder(orderNo, orderId ?? undefined);
          setLookupSource("booking");
        }
      } catch {
        if (looksLikeShopOrderNo) {
          data = await lookupBookingOrder(orderNo, orderId ?? undefined);
          setLookupSource("booking");
        } else {
          data = await lookupPublicOrder(orderNo, orderId ?? undefined);
          setLookupSource("order");
        }
      }
      setOrder(data);
      savePaymentResultSession({
        order_no: data.order_no || orderNo || null,
        order_id: data.order_id || orderId || null,
        payment_method: data.payment_method || paymentMethod || null,
      });
    } catch (err: unknown) {
      const message = err instanceof Error ? err.message : "Unable to load order details.";
      setError(message);
    } finally {
      setIsLoading(false);
    }
  }, [orderId, orderNo, paymentMethod]);

  useEffect(() => {
    void loadOrder();
  }, [loadOrder]);

  const latestUpload = useMemo(() => {
    if (!order?.uploads?.length) return null;
    return order.uploads[order.uploads.length - 1];
  }, [order?.uploads]);

  const openModal = () => {
    setIsModalOpen(true);
    setUploadError(null);
  };

  const closeModal = () => {
    setIsModalOpen(false);
    setSelectedFile(null);
    setPreviewUrl(null);
    setNote("");
  };

  useEffect(() => {
    return () => {
      if (previewUrl) {
        URL.revokeObjectURL(previewUrl);
      }
    };
  }, [previewUrl]);

  const handleFileChange = async (file: File | null) => {
    setUploadError(null);
    if (previewUrl) {
      URL.revokeObjectURL(previewUrl);
      setPreviewUrl(null);
    }
    if (!file) {
      setSelectedFile(null);
      return;
    }

    try {
      const normalized = await normalizePaymentSlipFile(file);
      setSelectedFile(normalized);
      if (normalized.type.startsWith("image/")) {
        setPreviewUrl(URL.createObjectURL(normalized));
      }
    } catch (err: unknown) {
      setSelectedFile(null);
      setUploadError(err instanceof Error ? err.message : "Unable to process this file.");
    }
  };

  // Prefer API truth over URL query params — stale ?payment_method=manual_transfer caused Billplz bookings to show Upload Slip.
  const resolvedPaymentMethod = order?.payment_method || paymentMethod || null;
  const isManualTransfer = resolvedPaymentMethod === "manual_transfer";
  const isBillplzPayment = Boolean(resolvedPaymentMethod?.startsWith("billplz_"))
    || String(order?.payment_provider ?? "").toLowerCase().includes("billplz");
  const isZeroAmountOrder = Number(order?.grand_total ?? 0) <= 0;
  const paymentStatusKey = String(order?.payment_status ?? "").toLowerCase();
  const statusKey = String(order?.status ?? "").toLowerCase();
  const isCancelled = ["cancelled", "expired", "voided"].includes(statusKey);
  const isPaid = paymentStatusKey === "paid";
  const isCompleted = statusKey === "completed";
  const isPaymentProofRejected = statusKey === "reject_payment_proof";
  const canUploadPaymentSlip =
    isManualTransfer &&
    !isZeroAmountOrder &&
    !isCancelled &&
    !isPaid &&
    !isCompleted;
  const canContinueBillplz =
    isBillplzPayment &&
    !isZeroAmountOrder &&
    !isCancelled &&
    !isPaid &&
    !isCompleted &&
    (Boolean(order?.payment_url) || Number(order?.checkout_order_id ?? 0) > 0 || lookupSource === "order");
  const showUploadReminderHeading = canUploadPaymentSlip && Boolean(order);

  const displayStatus = isCancelled
    ? (statusKey === "expired" ? "Expired" : "Cancelled")
    : isPaymentProofRejected
      ? "Payment Proof Rejected"
      : isPaid && (statusKey === "confirmed" || statusKey === "hold")
        ? "Payment Confirmed"
        : order?.status || "";

  const statusBadgeClass = isCancelled || isPaymentProofRejected
    ? "border-[var(--status-error-border)] bg-[var(--status-error-bg)] text-[color:var(--status-error)]"
    : isPaid || isCompleted
      ? "border-[var(--status-success-border)] bg-[var(--status-success-bg)] text-[color:var(--status-success)]"
      : paymentStatusKey === "unpaid" || statusKey === "hold" || statusKey === "pending"
        ? "border-[var(--status-warning-border)] bg-[var(--status-warning-bg)] text-[color:var(--status-warning-text)]"
        : "border-transparent bg-[var(--muted)]/60 text-[var(--foreground)]/70";

  const handleContinueBillplz = async () => {
    if (!order) return;
    setUploadError(null);
    if (order.payment_url) {
      window.location.href = order.payment_url;
      return;
    }

    const checkoutOrderId = Number(order.checkout_order_id ?? (lookupSource === "order" ? order.order_id : 0));
    if (!(checkoutOrderId > 0)) {
      setUploadError("Online payment link is unavailable. Please open My Transactions or place a new booking.");
      return;
    }

    setIsContinuingPayment(true);
    try {
      const method =
        resolvedPaymentMethod === "billplz_fpx" || resolvedPaymentMethod === "billplz_online_banking"
          ? "billplz_online_banking"
          : resolvedPaymentMethod === "billplz_card" || resolvedPaymentMethod === "billplz_credit_card"
            ? "billplz_credit_card"
            : undefined;
      const response = await payPublicOrder(checkoutOrderId, method ? { payment_method: method } : undefined);
      window.location.href = response.redirect_url;
    } catch (err: unknown) {
      setUploadError(err instanceof Error ? err.message : "Unable to continue online payment.");
    } finally {
      setIsContinuingPayment(false);
    }
  };

  const handleUpload = async () => {
    if (!order || !selectedFile) return;
    if (!canUploadPaymentSlip) {
      setUploadError("Payment slip upload is not available for this booking.");
      return;
    }

    setIsUploading(true);
    setUploadError(null);

    try {
      const fileToUpload = await normalizePaymentSlipFile(selectedFile);
      if (lookupSource === "booking") {
        await uploadBookingOrderSlip(order.order_id, order.order_no, fileToUpload, note.trim() || undefined);
      } else {
        await uploadPublicOrderSlip(order.order_id, fileToUpload, note.trim() || undefined);
      }
      setUploadMessage("Slip submitted • Pending verification");
      closeModal();
      setIsSuccessModalOpen(true);
      void loadOrder();
    } catch (err: unknown) {
      const message = err instanceof Error ? err.message : "Failed to upload payment slip.";
      setUploadError(message);
    } finally {
      setIsUploading(false);
    }
  };

  return (
    <main className="mx-auto max-w-xl px-4 py-16 text-center text-[var(--foreground)]">
      {isCancelled && order ? (
        <>
          <h1 className="text-3xl font-semibold">Order cancelled</h1>
          <p className="mt-3 text-lg text-[var(--foreground)]/80">
            This order is no longer active. If payment was not completed in time, please place a new booking.
          </p>
        </>
      ) : isPaymentProofRejected ? (
        <>
          <h1 className="text-3xl font-semibold">Payment proof rejected</h1>
          <p className="mt-3 text-lg text-[var(--foreground)]/80">
            Your previous slip could not be verified. Please upload a clear new payment slip.
          </p>
        </>
      ) : showUploadReminderHeading ? (
        <>
          <h1 className="text-3xl font-semibold">⚠️ One Last Step!</h1>
          <p className="mt-3 text-lg text-[var(--foreground)]/80">Please upload your payment receipt below</p>
        </>
      ) : (
        <h1 className="text-3xl font-semibold">Thank you for your order!</h1>
      )}

      <p className="mt-4 text-sm text-[var(--foreground)]/80">
        Your order number is <span className="font-mono font-semibold">{orderNo || (orderId ? `#${orderId}` : "-")}</span>.
      </p>

      {isLoading && <p className="mt-4 text-sm text-[var(--foreground)]/70">Loading order details...</p>}
      {error && <p className="mt-4 text-sm text-[color:var(--status-error)]">{error}</p>}

      {order && (
        <div className="mt-6 space-y-4 text-left text-sm text-[var(--foreground)]">
          {(order.contact_name || order.contact_phone || (order.bookings && order.bookings.length > 0)) ? (
            <>
              <button
                type="button"
                onClick={() => setIsDetailsOpen(true)}
                className="group w-full rounded-2xl border border-[var(--card-border)] bg-[var(--card)]/95 p-4 text-left shadow-sm transition hover:border-[var(--accent)]/35 hover:shadow-md"
              >
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="text-[11px] font-semibold uppercase tracking-[0.16em] text-[var(--accent-strong)]">
                      Booking details
                    </p>
                    {order.contact_name ? (
                      <p className="mt-2 truncate text-base font-semibold text-[var(--foreground)]">
                        {order.contact_name}
                      </p>
                    ) : null}
                    {order.contact_phone ? (
                      <p className={`${order.contact_name ? "mt-0.5" : "mt-2"} truncate text-sm text-[var(--foreground)]/75`}>
                        {order.contact_phone}
                      </p>
                    ) : !order.contact_name ? (
                      <p className="mt-2 text-sm text-[var(--foreground)]/75">Tap to review your booking</p>
                    ) : null}
                  </div>
                  <span className="mt-0.5 inline-flex shrink-0 items-center gap-1 rounded-full bg-[var(--muted)]/55 px-3 py-1 text-xs font-semibold text-[var(--foreground)] transition group-hover:bg-[var(--accent)] group-hover:text-white">
                    View
                    <svg className="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden>
                      <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
                    </svg>
                  </span>
                </div>
              </button>

              {isDetailsOpen ? (
                <div
                  className="fixed inset-0 z-[60] flex items-end justify-center bg-black/40 px-0 backdrop-blur-sm sm:items-center sm:px-4"
                  role="dialog"
                  aria-modal="true"
                  aria-labelledby="booking-details-title"
                  onClick={() => setIsDetailsOpen(false)}
                >
                  <div
                    className="flex max-h-[min(88dvh,40rem)] w-full max-w-md flex-col overflow-hidden rounded-t-2xl border border-[var(--card-border)] bg-[var(--card)] shadow-2xl sm:rounded-2xl"
                    onClick={(event) => event.stopPropagation()}
                  >
                    <div className="flex shrink-0 items-start justify-between gap-3 border-b border-[var(--card-border)] px-5 py-4">
                      <div>
                        <p id="booking-details-title" className="text-lg font-semibold text-[var(--foreground)]">
                          Booking details
                        </p>
                        <p className="mt-0.5 text-xs text-[var(--foreground)]/65">Please confirm this looks right.</p>
                      </div>
                      <button
                        type="button"
                        onClick={() => setIsDetailsOpen(false)}
                        className="rounded-lg p-1.5 text-[var(--foreground)]/60 transition hover:bg-[var(--muted)]/50 hover:text-[var(--foreground)]"
                        aria-label="Close"
                      >
                        <svg className="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden>
                          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12" />
                        </svg>
                      </button>
                    </div>

                    <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4 text-sm">
                      {(order.contact_name || order.contact_phone) ? (
                        <div className="rounded-xl bg-[var(--muted)]/35 px-4 py-3">
                          {order.contact_name ? (
                            <p className="font-semibold text-[var(--foreground)]">{order.contact_name}</p>
                          ) : null}
                          {order.contact_phone ? (
                            <p className="mt-0.5 text-[var(--foreground)]/75">{order.contact_phone}</p>
                          ) : null}
                        </div>
                      ) : null}

                      {(order.bookings ?? []).map((booking, index) => {
                        const when = booking.start_at
                          ? formatBookingDateTime({
                              starts_at: booking.start_at,
                              end_at: booking.end_at,
                            })
                          : null;

                        return (
                          <div
                            key={booking.booking_code}
                            className="rounded-xl border border-[var(--card-border)] px-4 py-3"
                          >
                            {(order.bookings?.length ?? 0) > 1 ? (
                              <p className="mb-2 text-[11px] font-semibold uppercase tracking-[0.14em] text-[var(--foreground)]/50">
                                Appointment {index + 1}
                              </p>
                            ) : null}
                            <div className="min-w-0">
                              {booking.service_name ? (
                                <>
                                  <p className="break-words font-semibold text-[var(--foreground)]">{booking.service_name}</p>
                                  {booking.service_cn_name ? (
                                    <p className="break-words text-xs text-[var(--foreground)]/65">{booking.service_cn_name}</p>
                                  ) : null}
                                </>
                              ) : (
                                <p className="font-semibold text-[var(--foreground)]">Appointment</p>
                              )}
                            </div>
                            <div className="mt-3 space-y-2 text-[var(--foreground)]/80">
                              {typeof booking.amount === "number" ? (
                                <div className="flex items-start justify-between gap-3">
                                  <span className="shrink-0 text-[var(--foreground)]/60">Deposit</span>
                                  <span className="text-right font-semibold text-[var(--foreground)]">
                                    RM {Number(booking.amount).toFixed(2)}
                                  </span>
                                </div>
                              ) : null}
                              {booking.staff_name ? (
                                <div className="flex items-start justify-between gap-3">
                                  <span className="shrink-0 text-[var(--foreground)]/60">Staff</span>
                                  <span className="text-right font-medium text-[var(--foreground)]">{booking.staff_name}</span>
                                </div>
                              ) : null}
                              {when ? (
                                <div className="flex items-start justify-between gap-3">
                                  <span className="shrink-0 text-[var(--foreground)]/60">When</span>
                                  <span className="text-right font-medium text-[var(--foreground)]">{when}</span>
                                </div>
                              ) : null}
                              {booking.branch_name ? (
                                <div className="flex items-start justify-between gap-3">
                                  <span className="shrink-0 text-[var(--foreground)]/60">Branch</span>
                                  <span className="text-right font-medium text-[var(--foreground)]">{booking.branch_name}</span>
                                </div>
                              ) : null}
                              <div className="flex items-start justify-between gap-3">
                                <span className="shrink-0 text-[var(--foreground)]/60">Booking</span>
                                <span className="break-all text-right font-mono text-xs font-semibold text-[var(--foreground)]">
                                  {booking.booking_code}
                                </span>
                              </div>
                            </div>

                            {(booking.add_ons ?? []).length > 0 ? (
                              <div className="mt-3 rounded-lg bg-[var(--muted)]/30 px-3 py-2">
                                <p className="text-[10px] font-semibold uppercase tracking-[0.14em] text-[var(--foreground)]/50">
                                  Add-ons
                                </p>
                                <ul className="mt-1.5 space-y-1">
                                  {(booking.add_ons ?? []).map((addon, addonIndex) => (
                                    <li key={`${booking.booking_code}-addon-${addonIndex}`} className="text-sm text-[var(--foreground)]">
                                      <span className="font-medium">+ {addon.name}</span>
                                      {addon.cn_name ? (
                                        <span className="mt-0.5 block text-xs text-[var(--foreground)]/60">{addon.cn_name}</span>
                                      ) : null}
                                    </li>
                                  ))}
                                </ul>
                              </div>
                            ) : null}

                            {booking.customer_remarks ? (
                              <div className="mt-3 rounded-lg bg-[var(--muted)]/30 px-3 py-2">
                                <p className="text-[10px] font-semibold uppercase tracking-[0.14em] text-[var(--foreground)]/50">
                                  Remarks
                                </p>
                                <p className="mt-1.5 whitespace-pre-wrap break-words text-sm text-[var(--foreground)]">
                                  {booking.customer_remarks}
                                </p>
                              </div>
                            ) : null}

                            {(booking.photos ?? []).length > 0 ? (
                              <div className="mt-3">
                                <p className="text-[10px] font-semibold uppercase tracking-[0.14em] text-[var(--foreground)]/50">
                                  Reference photo
                                </p>
                                <div className="mt-2 grid grid-cols-3 gap-2">
                                  {(booking.photos ?? []).map((photo) =>
                                    photo.file_url ? (
                                      <button
                                        key={photo.id}
                                        type="button"
                                        onClick={() =>
                                          setPreviewPhoto({
                                            url: photo.file_url as string,
                                            alt: photo.original_name || "Reference photo",
                                          })
                                        }
                                        className="relative aspect-square overflow-hidden rounded-lg border border-[var(--card-border)] bg-[var(--muted)]/30 transition hover:opacity-90"
                                      >
                                        {/* eslint-disable-next-line @next/next/no-img-element */}
                                        <img
                                          src={photo.file_url}
                                          alt={photo.original_name || "Reference photo"}
                                          className="h-full w-full object-cover"
                                        />
                                      </button>
                                    ) : null,
                                  )}
                                </div>
                              </div>
                            ) : null}
                          </div>
                        );
                      })}
                    </div>

                    <div className="shrink-0 border-t border-[var(--card-border)] px-5 py-4">
                      <button
                        type="button"
                        onClick={() => setIsDetailsOpen(false)}
                        className="w-full rounded-xl bg-[var(--accent)] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-[var(--accent-strong)]"
                      >
                        Close
                      </button>
                    </div>
                  </div>
                </div>
              ) : null}
            </>
          ) : null}

          <div className="rounded-lg border border-[var(--card-border)] bg-[var(--card)]/90 p-4 shadow-sm">
            <p className="font-medium">Order Summary</p>
            <div className="mt-2 space-y-2 text-[var(--foreground)]/80">
              <div className="flex items-center justify-between">
                <span className="text-[var(--foreground)]/70">Deposit</span>
                <span className="font-semibold">RM {Number(order.grand_total).toFixed(2)}</span>
              </div>
              <div className="flex items-center justify-between">
                <span className="text-[var(--foreground)]/70">Status</span>
                <span className={`rounded-full border px-3 py-1 text-xs font-semibold uppercase tracking-wide ${statusBadgeClass}`}>
                  {displayStatus}
                </span>
              </div>
              <div className="flex items-center justify-between">
                <span className="text-[var(--foreground)]/70">Payment Status</span>
                <span className="rounded-full bg-[var(--muted)]/60 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-[var(--foreground)]/70">
                  {order.payment_status}
                </span>
              </div>
              <div className="flex items-center justify-between">
                <span className="text-[var(--foreground)]/70">Payment Method</span>
                <span className="font-medium">
                  {isZeroAmountOrder
                    ? "No payment required"
                    : paymentMethodLabel(resolvedPaymentMethod, order.payment_provider)}
                </span>
              </div>
              {isManualTransfer && !isZeroAmountOrder && !isCancelled && (isPaid || isCompleted) ? (
                <p className="mt-3 rounded-md bg-[var(--status-success-bg)] px-3 py-2 text-xs font-medium text-[var(--status-success)]">
                  Payment received. No further slip upload is needed.
                </p>
              ) : null}
            </div>
            {/* {order.receipt_public_url ? (
              <a
                href={order.receipt_public_url}
                target="_blank"
                rel="noreferrer"
                className="mt-4 inline-flex w-full items-center justify-center gap-2 rounded bg-[var(--accent)] px-4 py-2 text-sm font-medium text-white transition hover:bg-[var(--accent-strong)]"
              >
                <i className="fa-solid fa-receipt text-xs" />
                View Receipt
              </a>
            ) : null} */}
          </div>

          {/* {isZeroAmountOrder ? (
            <p className="text-center text-sm text-[var(--status-success)]">
              This booking is confirmed. No payment was required.
            </p>
          ) : null} */}

          {canContinueBillplz ? (
            <div className="rounded-lg border border-[var(--card-border)] bg-[var(--card)]/90 p-4 shadow-sm">
              <p className="font-medium">Complete online payment</p>
              <p className="mt-2 text-xs text-[var(--foreground)]/80">
                This booking uses Billplz. Continue to the payment page to finish your deposit.
              </p>
              <button
                type="button"
                onClick={() => void handleContinueBillplz()}
                disabled={isContinuingPayment}
                className="mt-4 w-full rounded bg-[var(--accent)] px-4 py-2 text-sm font-medium text-white transition hover:bg-[var(--accent-strong)] disabled:cursor-not-allowed disabled:opacity-60"
              >
                {isContinuingPayment ? "Redirecting..." : "Continue to Billplz"}
              </button>
              {uploadError ? <p className="mt-2 text-xs text-[color:var(--status-error)]">{uploadError}</p> : null}
            </div>
          ) : null}

          {canUploadPaymentSlip ? (
            <div className="rounded-lg border border-[var(--card-border)] bg-[var(--card)]/90 p-4 shadow-sm">
              <p className="font-medium">Manual Bank Transfer</p>
              {order.bank_account ? (
                <div className="mt-2 space-y-1 text-[var(--foreground)]/80">
                  <p>
                    <span className="font-semibold">Bank:</span> {order.bank_account.bank_name}
                  </p>
                  <p>
                    <span className="font-semibold">Account Name:</span> {order.bank_account.account_name}
                  </p>
                  <p>
                    <span className="font-semibold">Account Number:</span> {order.bank_account.account_no ?? order.bank_account.account_number}
                  </p>
                  {order.bank_account.qr_image_url && (
                    <div className={`mt-3 ${bankQrImageStandardClass}`}>
                      <Image
                        src={order.bank_account.qr_image_url}
                        alt="Bank QR"
                        width={BANK_QR_IMAGE_WIDTH}
                        height={BANK_QR_IMAGE_HEIGHT}
                        className="h-full w-full object-contain"
                      />
                    </div>
                  )}
                  {order.bank_account.instructions && (
                    <p className="whitespace-pre-wrap text-[var(--foreground)]/70">{order.bank_account.instructions}</p>
                  )}
                </div>
              ) : (
                <p className="mt-2 text-[var(--foreground)]/70">Bank information will be shared by our team.</p>
              )}

              <div className="mt-4 space-y-2">
                {isPaymentProofRejected ? (
                  <p className="rounded-md bg-[var(--status-error-bg)] px-3 py-2 text-xs font-medium text-[color:var(--status-error)]">
                    Previous payment proof was rejected. Please upload a clear new slip.
                  </p>
                ) : (
                  <p className="text-xs text-[var(--foreground)]/80">After transfer, please upload your payment slip within 24 hours.</p>
                )}
                {!latestUpload && !isPaymentProofRejected && (
                  <p className="text-xs text-[var(--foreground)]/80">Upload your bank-in slip</p>
                )}
                {(!latestUpload || isPaymentProofRejected) && (
                  <button
                    type="button"
                    onClick={openModal}
                    className="w-full rounded bg-[var(--accent)] px-4 py-2 text-sm font-medium text-white transition hover:bg-[var(--accent-strong)]"
                  >
                    {isPaymentProofRejected ? "Upload New Slip" : "Upload Slip"}
                  </button>
                )}
                {latestUpload && !isPaymentProofRejected && (
                  <div className="text-xs text-[var(--foreground)]/70 space-y-1">
                    <p>Latest upload: {latestUpload.created_at}</p>
                    <p className="font-medium text-[var(--accent-strong)]">Slip submitted • Pending verification</p>
                    <button
                      type="button"
                      onClick={openModal}
                      className="mt-2 w-full rounded bg-[var(--accent)] px-4 py-2 text-sm font-medium text-white transition hover:bg-[var(--accent-strong)]"
                    >
                      Reupload Slip
                    </button>
                  </div>
                )}
                {uploadMessage && <p className="text-xs text-[var(--status-success)]">{uploadMessage}</p>}
              </div>
            </div>
          ) : null}

          {!isManualTransfer && !isBillplzPayment && !isZeroAmountOrder && (
            <p className="text-center text-sm text-[var(--foreground)]/80">
              If you completed the online payment, you will receive an email confirmation shortly.
            </p>
          )}
          {isBillplzPayment && !canContinueBillplz && !isPaid && !isCancelled && !isZeroAmountOrder && (
            <p className="text-center text-sm text-[var(--foreground)]/80">
              If you completed the online payment, you will receive an email confirmation shortly.
            </p>
          )}
        </div>
      )}

      <div className="mt-8 flex justify-center gap-3 text-sm">
        <Link
          href="/booking"
          className="rounded border border-[var(--accent)] bg-[var(--card)]/80 px-4 py-2 text-[var(--foreground)] transition-colors hover:bg-[var(--muted)]/70"
        >
          Continue browsing
        </Link>
        <Link
          href="/account/bookings"
          className="rounded bg-[var(--accent)] px-4 py-2 text-white transition-colors hover:bg-[var(--accent-strong)]"
        >
          My Bookings
        </Link>
      </div>

      {isModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/30 px-4 py-6">
          <div className="w-full max-w-2xl rounded-lg bg-[var(--card)] shadow-xl">
            <div className="flex items-center justify-between border-b border-[var(--muted)] px-6 py-4">
              <h3 className="text-lg font-semibold text-[var(--accent-strong)]">Upload Payment Slip</h3>
              <button
                type="button"
                onClick={closeModal}
                className="rounded-full p-1 text-[var(--accent-strong)] transition hover:bg-[var(--background-soft)]"
                aria-label="Close"
              >
                <svg
                  xmlns="http://www.w3.org/2000/svg"
                  fill="none"
                  viewBox="0 0 24 24"
                  strokeWidth="2"
                  stroke="currentColor"
                  className="h-5 w-5"
                >
                  <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
                </svg>
              </button>
            </div>

            <div className="px-6 py-4">
              <div className="flex flex-col gap-6 md:flex-row">
                <div className="w-full md:w-1/2">
                  <div className="space-y-3">
                    <p className="text-left text-xs text-[color:var(--status-error)]">* Required</p>
                    <div className="flex h-48 w-full items-center justify-center overflow-hidden rounded-lg border border-[var(--muted)] bg-[var(--background-soft)]">
                      {previewUrl ? (
                        <Image src={previewUrl} alt="Slip preview" width={192} height={192} className="h-full w-full object-contain" unoptimized />
                      ) : selectedFile && !previewUrl ? (
                        <div className="p-4 text-center">
                          <p className="break-all text-sm font-medium text-[var(--accent-strong)]">{selectedFile.name}</p>
                          <p className="mt-1 text-xs text-[var(--accent-strong)]">PDF file selected</p>
                        </div>
                      ) : (
                        <div className="p-4 text-center">
                          <svg className="mx-auto h-12 w-12 text-[var(--muted)]" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                          </svg>
                          <p className="mt-2 text-sm text-[var(--accent-strong)]">No file chosen</p>
                        </div>
                      )}
                    </div>

                    <label className="block cursor-pointer">
                      <input
                        type="file"
                        accept={PAYMENT_SLIP_ACCEPT}
                        onChange={(e) => void handleFileChange(e.target.files?.[0] ?? null)}
                        className="hidden"
                      />
                      <div className="w-full rounded-lg border border-[var(--muted)] bg-[var(--background-soft)] px-4 py-2 text-center text-sm font-semibold text-[var(--accent-strong)] transition hover:bg-[var(--muted)]">
                        {selectedFile ? "Choose Different File" : "Choose File"}
                      </div>
                    </label>
                    {selectedFile && (
                      <p className="break-all px-2 text-center text-xs text-[color:var(--text-muted)]">{selectedFile.name}</p>
                    )}

                    <p className="text-center text-xs text-[color:var(--status-error)] opacity-70">
                      * {PAYMENT_SLIP_HINT}
                    </p>
                  </div>
                </div>

                <div className="w-full space-y-4 md:w-1/2">
                  <div>
                    <label className="block text-left text-sm">
                      <span className="mb-2 block font-medium text-[var(--accent-stronger)]">Note (Optional)</span>
                      <textarea
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        placeholder="Add any additional notes about your payment..."
                        className="mt-1 h-32 w-full resize-none rounded-lg border border-[var(--input-border)] bg-[var(--input-bg)] px-3 py-2 text-sm leading-relaxed focus:border-[var(--accent-strong)] focus:outline-none focus:ring-2 focus:ring-[var(--ring)]/20"
                      />
                    </label>
                  </div>

                  {uploadError && (
                    <div className="rounded-lg border border-[var(--status-error-border)] bg-[var(--status-error-bg)] px-3 py-2">
                      <p className="text-xs text-[color:var(--status-error)]">{uploadError}</p>
                    </div>
                  )}
                </div>
              </div>
            </div>

            <div className="flex items-center justify-end gap-3 border-t border-[var(--muted)] px-6 py-4">
              <button
                type="button"
                onClick={closeModal}
                className="rounded-md px-4 py-2 text-sm font-semibold text-[color:var(--text-muted)] transition hover:bg-[var(--muted)]/40"
                disabled={isUploading}
              >
                Cancel
              </button>
              <button
                type="button"
                onClick={handleUpload}
                disabled={!selectedFile || isUploading}
                className="rounded-md bg-[var(--accent)] px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-[var(--accent-stronger)] disabled:cursor-not-allowed disabled:opacity-70"
              >
                {isUploading ? "Uploading..." : "Confirm Upload"}
              </button>
            </div>
          </div>
        </div>
      )}

      <SlipUploadSuccessModal
        isOpen={isSuccessModalOpen}
        onClose={() => setIsSuccessModalOpen(false)}
        orderNo={order?.order_no ?? orderNo}
        amount={order?.grand_total}
        entityLabel={lookupSource === "booking" ? "booking" : "order"}
      />

      {previewPhoto ? (
        <div
          className="fixed inset-0 z-[70] flex items-center justify-center bg-black/70 px-4 backdrop-blur-sm"
          role="dialog"
          aria-modal="true"
          aria-label="Reference photo"
          onClick={() => setPreviewPhoto(null)}
        >
          <div
            className="relative w-full max-w-lg overflow-hidden rounded-2xl bg-[var(--card)] shadow-2xl"
            onClick={(event) => event.stopPropagation()}
          >
            <div className="flex items-center justify-between gap-3 border-b border-[var(--card-border)] px-4 py-3">
              <p className="text-sm font-semibold text-[var(--foreground)]">Reference photo</p>
              <button
                type="button"
                onClick={() => setPreviewPhoto(null)}
                className="rounded-lg p-1.5 text-[var(--foreground)]/60 transition hover:bg-[var(--muted)]/50 hover:text-[var(--foreground)]"
                aria-label="Close"
              >
                <svg className="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden>
                  <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12" />
                </svg>
              </button>
            </div>
            <div className="bg-black/5 p-3">
              {/* eslint-disable-next-line @next/next/no-img-element */}
              <img
                src={previewPhoto.url}
                alt={previewPhoto.alt}
                className="mx-auto max-h-[min(70dvh,32rem)] w-full rounded-xl object-contain"
              />
            </div>
          </div>
        </div>
      ) : null}
    </main>
  );
}
