"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import Image from "next/image";
import Link from "next/link";
import { lookupOrder, payOrder, uploadPaymentSlip, OrderLookupResponse } from "@/lib/apiClient";
import { bankQrImageStandardClass, BANK_QR_IMAGE_HEIGHT, BANK_QR_IMAGE_WIDTH } from "@/lib/bankQrImage";
import { useCart } from "@/contexts/CartContext";
import SlipUploadSuccessModal from "@/components/orders/SlipUploadSuccessModal";
import { formatOrderPaymentMethod } from "@/lib/orderPaymentDisplay";
import { normalizePaymentSlipFile, PAYMENT_SLIP_ACCEPT, PAYMENT_SLIP_HINT } from "@/lib/normalizePaymentSlipFile";
import { savePaymentResultSession } from "@/lib/paymentResultSession";

type Props = {
  orderNo?: string | null;
  orderId?: number | null;
  paymentMethod?: string | null;
};

export default function ThankYouClient({ orderNo, orderId, paymentMethod }: Props) {
  const [order, setOrder] = useState<OrderLookupResponse | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [isDetailsOpen, setIsDetailsOpen] = useState(false);
  const [isSuccessModalOpen, setIsSuccessModalOpen] = useState(false);
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [note, setNote] = useState("");
  const [previewUrl, setPreviewUrl] = useState<string | null>(null);
  const [isUploading, setIsUploading] = useState(false);
  const [isContinuingPayment, setIsContinuingPayment] = useState(false);
  const [uploadMessage, setUploadMessage] = useState<string | null>(null);
  const [uploadError, setUploadError] = useState<string | null>(null);
  const { reloadCart } = useCart();

  const loadOrder = useCallback(async () => {
    setIsLoading(true);
    setError(null);
    try {
      const data = await lookupOrder(orderNo, orderId);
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

  useEffect(() => {
    if (order?.payment_status === "paid") {
      void reloadCart();
    }
  }, [order?.payment_status, reloadCart]);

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

  // Prefer API truth over URL query params — stale ?payment_method=manual_transfer can mis-render Billplz orders.
  const resolvedPaymentMethod = order?.payment_method || paymentMethod || null;
  const isManualTransfer = resolvedPaymentMethod === "manual_transfer";
  const isBillplzPayment = Boolean(resolvedPaymentMethod?.startsWith("billplz_"))
    || String(order?.payment_provider ?? "").toLowerCase().includes("billplz");
  const statusKey = String(order?.status ?? "").toLowerCase();
  const paymentStatusKey = String(order?.payment_status ?? "").toLowerCase();
  const isPaid = paymentStatusKey === "paid";
  const isCompleted = statusKey === "completed";
  const isCancelled = ["cancelled", "expired", "voided"].includes(statusKey);
  const isPaymentProofRejected = statusKey === "reject_payment_proof";
  const canUploadPaymentSlip =
    isManualTransfer &&
    !isCancelled &&
    !isPaid &&
    !isCompleted;
  const canContinueBillplz =
    isBillplzPayment &&
    !isCancelled &&
    !isPaid &&
    !isCompleted &&
    statusKey === "pending" &&
    paymentStatusKey === "unpaid";
  const showUploadReminderHeading = canUploadPaymentSlip && Boolean(order);

  const handleContinueBillplz = async () => {
    if (!order) return;
    setUploadError(null);
    if (order.payment_url) {
      window.location.href = order.payment_url;
      return;
    }

    setIsContinuingPayment(true);
    try {
      const response = await payOrder(order.order_id);
      if (response.redirect_url) {
        window.location.href = response.redirect_url;
        return;
      }
      setUploadError("Unable to continue online payment.");
    } catch (err: unknown) {
      const message =
        typeof err === "object" && err && "data" in (err as never)
          ? // eslint-disable-next-line @typescript-eslint/no-explicit-any
            ((err as any).data?.message as string | undefined) ?? "Unable to continue online payment."
          : err instanceof Error
            ? err.message
            : "Unable to continue online payment.";
      setUploadError(message);
    } finally {
      setIsContinuingPayment(false);
    }
  };

  const handleUpload = async () => {
    if (!order || !selectedFile) return;
    if (!canUploadPaymentSlip) {
      setUploadError("Payment slip upload is not available for this order.");
      return;
    }

    setIsUploading(true);
    setUploadError(null);

    try {
      const fileToUpload = await normalizePaymentSlipFile(selectedFile);
      await uploadPaymentSlip(order.order_id, fileToUpload, note.trim() || undefined);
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

  const displayStatus = useMemo(() => {
    if (!order) return "";
    const statusKey = order.status ? order.status.toLowerCase() : "";
    const paymentStatusKey = order.payment_status ? order.payment_status.toLowerCase() : "";
    
    if (statusKey === "cancelled") {
      return "Cancelled";
    }
    if (paymentStatusKey === "failed") {
      return "Payment Failed";
    }
    if (statusKey === "reject_payment_proof") {
      return "Payment Proof Rejected";
    }
    if (statusKey === "pending" && paymentStatusKey === "unpaid") {
      return "Awaiting Payment";
    }
    if (statusKey === "processing" && paymentStatusKey === "unpaid") {
      return "Waiting for Verification";
    }
    if (statusKey === "confirmed" && paymentStatusKey === "paid") {
      return "Payment Confirmed";
    }
    if (statusKey === "processing" && paymentStatusKey === "paid") {
      return "Preparing";
    }
    if (statusKey === "ready_for_pickup" && paymentStatusKey === "paid") {
      return "Ready for Pickup";
    }
    if (statusKey === "shipped") {
      return "Shipped";
    }
    if (statusKey === "completed") {
      return "Completed";
    }
    return order.status;
  }, [order]);

  const badgeStyle = useMemo(() => {
    if (!order) return "bg-[var(--muted)]/60 text-[var(--foreground)] border-transparent";
    const statusKey = order.status ? order.status.toLowerCase() : "";
    const paymentStatusKey = order.payment_status ? order.payment_status.toLowerCase() : "";
    
    if (statusKey === "cancelled" || paymentStatusKey === "failed" || statusKey === "reject_payment_proof") {
      return "bg-[var(--status-error-bg)] text-[color:var(--status-error)] border-[var(--status-error-border)]";
    }
    if ((statusKey === "pending" && paymentStatusKey === "unpaid") || (statusKey === "processing" && paymentStatusKey === "unpaid")) {
      return "bg-[var(--status-warning-bg)] text-[color:var(--status-warning-text)] border-[var(--status-warning-border)]";
    }
    if ((statusKey === "confirmed" && paymentStatusKey === "paid") || (statusKey === "processing" && paymentStatusKey === "paid") || (statusKey === "ready_for_pickup" && paymentStatusKey === "paid") || statusKey === "shipped" || statusKey === "completed") {
      return "bg-[var(--status-success-bg)] text-[color:var(--status-success)] border-[var(--status-success-border)]";
    }
    return "bg-[var(--muted)]/60 text-[var(--foreground)] border-transparent";
  }, [order]);

  return (
    <main className="mx-auto max-w-xl px-4 py-16 text-center text-[var(--foreground)]">
      {isCancelled && order ? (
        <>
          <h1 className="text-3xl font-semibold">Order cancelled</h1>
          <p className="mt-3 text-lg text-[var(--foreground)]/80">
            This order is no longer active. If payment was not completed in time, please place a new order.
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
        Your order number is <span className="font-mono font-semibold">{orderNo}</span>.
      </p>

      {isLoading && <p className="mt-4 text-sm text-[var(--foreground)]/70">Loading order details...</p>}
      {error && <p className="mt-4 text-sm text-[color:var(--status-error)]">{error}</p>}

      {order && (
        <div className="mt-6 space-y-4 text-left text-sm text-[var(--foreground)]">
          {(order.contact_name || order.contact_phone || (order.items && order.items.length > 0)) ? (
            <>
              <button
                type="button"
                onClick={() => setIsDetailsOpen(true)}
                className="group w-full rounded-2xl border border-[var(--card-border)] bg-[var(--card)]/95 p-4 text-left shadow-sm transition hover:border-[var(--accent)]/35 hover:shadow-md"
              >
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="text-[11px] font-semibold uppercase tracking-[0.16em] text-[var(--accent-strong)]">
                      Order details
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
                      <p className="mt-2 text-sm text-[var(--foreground)]/75">Tap to review your order</p>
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
                  aria-labelledby="order-details-title"
                  onClick={() => setIsDetailsOpen(false)}
                >
                  <div
                    className="flex max-h-[min(88dvh,40rem)] w-full max-w-md flex-col overflow-hidden rounded-t-2xl border border-[var(--card-border)] bg-[var(--card)] shadow-2xl sm:rounded-2xl"
                    onClick={(event) => event.stopPropagation()}
                  >
                    <div className="flex shrink-0 items-start justify-between gap-3 border-b border-[var(--card-border)] px-5 py-4">
                      <div>
                        <p id="order-details-title" className="text-lg font-semibold text-[var(--foreground)]">
                          Order details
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

                      {(order.items ?? []).length > 0 ? (
                        <div className="space-y-2">
                          {(order.items ?? []).map((item, index) => (
                            <div
                              key={`${item.name}-${index}`}
                              className="flex items-start gap-3 rounded-xl border border-[var(--card-border)] px-3 py-3"
                            >
                              <div className="relative h-14 w-14 shrink-0 overflow-hidden rounded-lg bg-[var(--muted)]/40">
                                {item.image_url ? (
                                  // eslint-disable-next-line @next/next/no-img-element
                                  <img
                                    src={item.image_url}
                                    alt={item.name}
                                    className="h-full w-full object-cover"
                                  />
                                ) : (
                                  <div className="flex h-full w-full items-center justify-center text-[10px] font-medium text-[var(--foreground)]/40">
                                    No photo
                                  </div>
                                )}
                              </div>
                              <div className="min-w-0 flex-1">
                                <p className="break-words font-semibold text-[var(--foreground)]">{item.name}</p>
                                {item.variant_name ? (
                                  <p className="break-words text-xs text-[var(--foreground)]/65">{item.variant_name}</p>
                                ) : null}
                                <p className="mt-1 text-sm font-semibold text-[var(--foreground)]">
                                  RM {Number(item.line_total ?? 0).toFixed(2)}
                                </p>
                                <p className="mt-0.5 text-xs text-[var(--foreground)]/60">
                                  Qty {item.quantity}
                                  {item.quantity > 1 && typeof item.unit_price === "number"
                                    ? ` · RM ${Number(item.unit_price).toFixed(2)} each`
                                    : ""}
                                </p>
                              </div>
                            </div>
                          ))}
                        </div>
                      ) : null}

                      {order.pickup_store?.name ? (
                        <div className="rounded-xl border border-[var(--card-border)] px-4 py-3">
                          <div className="flex items-start justify-between gap-3">
                            <span className="shrink-0 text-[var(--foreground)]/60">Pickup</span>
                            <span className="text-right font-medium text-[var(--foreground)]">{order.pickup_store.name}</span>
                          </div>
                        </div>
                      ) : null}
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
                <span className="text-[var(--foreground)]/70">Amount</span>
                <span className="font-semibold">RM {Number(order.grand_total).toFixed(2)}</span>
              </div>
              <div className="flex items-center justify-between">
                <span className="text-[var(--foreground)]/70">Status</span>
                <span className={`rounded-full border px-3 py-1 text-xs font-semibold uppercase tracking-wide ${badgeStyle}`}>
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
                  {formatOrderPaymentMethod(resolvedPaymentMethod)}
                </span>
              </div>
              {isManualTransfer && !isCancelled && (isPaid || isCompleted) ? (
                <p className="mt-3 rounded-md bg-[var(--status-success-bg)] px-3 py-2 text-xs font-medium text-[var(--status-success)]">
                  Payment received. No further slip upload is needed.
                </p>
              ) : null}
            </div>
          </div>

          {canContinueBillplz ? (
            <div className="rounded-lg border border-[var(--card-border)] bg-[var(--card)]/90 p-4 shadow-sm">
              <p className="font-medium">Complete online payment</p>
              <p className="mt-2 text-xs text-[var(--foreground)]/80">
                This order uses Billplz. Continue to the payment page to finish checkout.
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
                  {/* {order.bank_account.branch && (
                    <p>
                      <span className="font-semibold">Branch:</span> {order.bank_account.branch}
                    </p>
                  )}
                  {order.bank_account.swift_code && (
                    <p>
                      <span className="font-semibold">SWIFT:</span> {order.bank_account.swift_code}
                    </p>
                  )} */}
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
                ) : null}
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
              </div>
            </div>
          ) : null}

          {isBillplzPayment && !canContinueBillplz && !isPaid && !isCancelled ? (
            <p className="text-center text-sm text-[var(--foreground)]/80">
              If you completed the online payment, you will receive an email confirmation shortly.
            </p>
          ) : null}
          {!isManualTransfer && !isBillplzPayment ? (
            <p className="text-center text-sm text-[var(--foreground)]/80">
              If you completed the online payment, you will receive an email confirmation shortly.
            </p>
          ) : null}
        </div>
      )}

      <div className="mt-8 flex justify-center gap-3 text-sm">
        <Link
          href="/shop"
          className="rounded border border-[var(--accent)] bg-[var(--card)]/80 px-4 py-2 text-[var(--foreground)] transition-colors hover:bg-[var(--muted)]/70"
        >
          Continue Shopping
        </Link>
        <Link
          href="/account/orders"
          className="rounded bg-[var(--accent)] px-4 py-2 text-white transition-colors hover:bg-[var(--accent-strong)]"
        >
          View My Orders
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
              {/* Left side - Preview */}
              <div className="w-full md:w-1/2">
                <div className="space-y-3">
                  <p className="text-left text-xs text-[color:var(--status-error)]">
                    * Required
                  </p>
                  <div className="h-48 w-full overflow-hidden rounded-lg border border-[var(--muted)] bg-[var(--background-soft)] flex items-center justify-center">
                    {previewUrl ? (
                      <Image
                        src={previewUrl}
                        alt="Slip preview"
                        width={192}
                        height={192}
                        className="h-full w-full object-contain"
                        unoptimized
                      />
                      
                    ) : selectedFile && !previewUrl ? (
                      <div className="text-center p-4">
                        <p className="text-sm font-medium text-[var(--accent-strong)] break-words break-all">{selectedFile.name}</p>
                        <p className="text-xs text-[var(--accent-strong)] mt-1">PDF file selected</p>
                      </div>
                    ) : (
                      <div className="text-center p-4">
                        <svg className="mx-auto h-12 w-12 text-[var(--muted)]" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                        </svg>
                        <p className="text-sm text-[var(--accent-strong)] mt-2">No file chosen</p>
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
                    <p className="text-center text-xs text-[color:var(--text-muted)] break-words break-all px-2">
                      {selectedFile.name}
                    </p>
                  )}

                  <p className="text-center text-xs text-[color:var(--status-error)] opacity-70">
                    * {PAYMENT_SLIP_HINT}
                  </p>
                </div>
              </div>

              {/* Right side - Form */}
              <div className="w-full md:w-1/2 space-y-4">
                <div>
                  <label className="block text-left text-sm">
                    <span className="block text-[var(--accent-stronger)] font-medium mb-2">Note (Optional)</span>
                    <textarea
                      value={note}
                      onChange={(e) => setNote(e.target.value)}
                      placeholder="Add any additional notes about your payment..."
                      className="mt-1 h-32 w-full rounded-lg border border-[var(--input-border)] bg-[var(--input-bg)] px-3 py-2 text-sm leading-relaxed focus:border-[var(--accent-strong)] focus:outline-none focus:ring-2 focus:ring-[var(--ring)]/20 resize-none"
                    />
                  </label>
                </div>

                {uploadError && (
                  <div className="rounded-lg border border-[var(--status-error-border)] bg-[var(--status-error-bg)] px-3 py-2">
                    <p className="text-xs text-[color:var(--status-error)] ">{uploadError}</p>
                  </div>
                )}
              </div>
              </div>
            </div>

            {/* Footer - Buttons */}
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
      />
    </main>
  );
}
