"use client";

import { useEffect, useMemo, useState, useCallback, useRef } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import InternationalPhoneInput from "@/components/common/InternationalPhoneInput";
import { useAuth } from "@/contexts/AuthContext";
import { normalizeInternationalPhone } from "@/lib/phone";
import {
  ApiError,
  checkoutCart,
  getBookingBankAccounts,
  getBookingCart,
  getBookingDepositTncSettings,
  getBookingPaymentGateways,
  getCustomerWallet,
  getBillplzPaymentGatewayOptions,
  getMyServicePackages,
  getPublicBookingStoreLocations,
  payBooking,
  payPublicOrder,
  redeemServicePackage,
  releaseBookingCartPackageClaim,
  removeBookingCartItemPhoto,
  removeCartItem,
  removePackageCartItem,
  uploadBookingCartItemPhotos,
  updateBookingPackageCartItemQty,
  type PublicBookingBankAccount,
  type PublicBookingPaymentGateway,
  type BillplzPaymentGatewayOption,
} from "@/lib/apiClient";
import { bankQrImageCompactClass, BANK_QR_IMAGE_HEIGHT, BANK_QR_IMAGE_WIDTH } from "@/lib/bankQrImage";
import { savePaymentResultSession } from "@/lib/paymentResultSession";
import { BookingCart, ServicePackageAvailability } from "@/lib/types";

const TZ = process.env.NEXT_PUBLIC_TIMEZONE || "Asia/Kuala_Lumpur";
const SLOT_ITEM_UNAVAILABLE_MESSAGE =
  "This time slot is no longer available. Remove this item and choose a new time.";

function slotUnavailableSummaryMessage(count: number): string {
  if (count <= 1) {
    return "There is 1 time slot in your cart that is no longer available.";
  }

  return `There are ${count} time slots in your cart that are no longer available.`;
}

function parseUnavailableSlotItemIds(err: ApiError, cartItems: BookingCart["items"] | undefined): number[] {
  const payloadData = err.data?.data;
  if (
    payloadData &&
    typeof payloadData === "object" &&
    Array.isArray((payloadData as { unavailable_items?: unknown }).unavailable_items)
  ) {
    return (payloadData as { unavailable_items: Array<{ cart_item_id?: number }> }).unavailable_items
      .map((row) => Number(row?.cart_item_id ?? 0))
      .filter((id) => id > 0);
  }

  const ids = Array.isArray((payloadData as { unavailable_cart_item_ids?: unknown })?.unavailable_cart_item_ids)
    ? (payloadData as { unavailable_cart_item_ids: number[] }).unavailable_cart_item_ids
    : [];

  if (ids.length > 0) {
    return ids.map((id) => Number(id)).filter((id) => id > 0);
  }

  return (cartItems ?? []).map((item) => item.id);
}

function formatSlotRange(startAt: string, endAt: string) {
  const start = new Date(startAt);
  const end = new Date(endAt);
  const dateStr = start.toLocaleDateString("en-MY", {
    weekday: "long",
    day: "numeric",
    month: "short",
    year: "numeric",
    timeZone: TZ,
  });
  const t1 = start.toLocaleTimeString("en-MY", { hour: "2-digit", minute: "2-digit", timeZone: TZ });
  const t2 = end.toLocaleTimeString("en-MY", { hour: "2-digit", minute: "2-digit", timeZone: TZ });
  return { dateStr, timeRange: `${t1} – ${t2}` };
}

function secondsLeft(expiresAt: string) {
  return Math.max(0, Math.floor((new Date(expiresAt).getTime() - Date.now()) / 1000));
}

function formatDuration(sec: number) {
  const mm = String(Math.floor(sec / 60)).padStart(2, "0");
  const ss = String(sec % 60).padStart(2, "0");
  return `${mm}:${ss}`;
}

function isPremiumService(serviceType: string | null | undefined): boolean {
  return String(serviceType ?? "").toLowerCase() === "premium";
}

const FIELD_ERROR_ORDER = [
  "guest_name",
  "guest_phone",
  "guest_email",
  "billing_name",
  "billing_phone",
  "billing_email",
] as const;

function getFirstFieldErrorKey(errors: Record<string, string>): string | null {
  for (const key of FIELD_ERROR_ORDER) {
    if (errors[key]) return key;
  }
  return Object.keys(errors)[0] ?? null;
}

type PackagePickerAvailability = ServicePackageAvailability & {
  line_type: "main_service" | "addon";
  line_index: number;
  line_label: string;
  line_cn_label?: string | null;
};

interface CartDrawerProps {
  isOpen: boolean;
  onClose: () => void;
}

export function CartDrawer({ isOpen, onClose }: CartDrawerProps) {
  const router = useRouter();
  const { user } = useAuth();
  const [cart, setCart] = useState<BookingCart | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [isLoggedIn, setIsLoggedIn] = useState(false);
  const [guestName, setGuestName] = useState("");
  const [guestPhone, setGuestPhone] = useState("");
  const [guestEmail, setGuestEmail] = useState("");
  const [billingSameAsContact, setBillingSameAsContact] = useState(true);
  const [billingName, setBillingName] = useState("");
  const [billingPhone, setBillingPhone] = useState("");
  const [billingEmail, setBillingEmail] = useState("");
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [customerId, setCustomerId] = useState<number | null>(null);
  const [allowNoDepositBooking, setAllowNoDepositBooking] = useState(false);
  const [availableMap, setAvailableMap] = useState<Record<number, number>>({});
  const [availablePackagesMap, setAvailablePackagesMap] = useState<Record<number, PackagePickerAvailability[]>>({});
  const [packagePickerItemId, setPackagePickerItemId] = useState<number | null>(null);
  const [packagePickerBusyId, setPackagePickerBusyId] = useState<number | null>(null);
  const [claimedPackageNames, setClaimedPackageNames] = useState<Record<number, string>>({});
  const [gateways, setGateways] = useState<PublicBookingPaymentGateway[]>([]);
  const [customerWalletBalance, setCustomerWalletBalance] = useState<number | null>(null);
  const [bankAccounts, setBankAccounts] = useState<PublicBookingBankAccount[]>([]);
  const [selectedPaymentMethod, setSelectedPaymentMethod] = useState<"manual_transfer" | "billplz_online_banking" | "billplz_credit_card" | "customer_balance">("manual_transfer");
  const [selectedBankAccountId, setSelectedBankAccountId] = useState<number | null>(null);
  const [onlineBankingOptions, setOnlineBankingOptions] = useState<BillplzPaymentGatewayOption[]>([]);
  const [selectedBillplzGatewayOptionId, setSelectedBillplzGatewayOptionId] = useState<number | null>(null);
  const [packageActionItemId, setPackageActionItemId] = useState<number | null>(null);
  const [packageQtyBusyId, setPackageQtyBusyId] = useState<number | null>(null);
  const [photoBusyItemId, setPhotoBusyItemId] = useState<number | null>(null);
  const [depositTncEnabled, setDepositTncEnabled] = useState(false);
  const [depositTncText, setDepositTncText] = useState("");
  const [depositTncImage, setDepositTncImage] = useState<string | null>(null);
  const [depositTncImagePreviewOpen, setDepositTncImagePreviewOpen] = useState(false);
  const [paymentSummaryOpen, setPaymentSummaryOpen] = useState(false);
  const [unavailableSlotItemIds, setUnavailableSlotItemIds] = useState<number[]>([]);
  const [isCheckingOut, setIsCheckingOut] = useState(false);
  const [showBranchOnItems, setShowBranchOnItems] = useState(false);
  const fieldRefs = useRef<Record<string, HTMLElement | null>>({});
  const scrollContainerRef = useRef<HTMLDivElement>(null);
  const cartItemRefs = useRef<Record<number, HTMLElement | null>>({});
  const checkoutInFlightRef = useRef(false);

  const unavailableSlotItemIdSet = useMemo(() => new Set(unavailableSlotItemIds), [unavailableSlotItemIds]);

  const scrollToUnavailableSlots = useCallback((_itemIds: number[]) => {
    requestAnimationFrame(() => {
      scrollContainerRef.current?.scrollTo({ top: 0, behavior: "smooth" });
    });
  }, []);

  const scrollToField = useCallback((fieldKey: string) => {
    requestAnimationFrame(() => {
      const el = fieldRefs.current[fieldKey];
      if (!el) return;
      el.scrollIntoView({ behavior: "smooth", block: "center" });
      const focusable = el.querySelector<HTMLElement>("input:not([type='hidden']), textarea, select, button");
      focusable?.focus({ preventScroll: true });
    });
  }, []);

  const loadCart = useCallback(async () => {
    try {
      const data = await getBookingCart();
      setCart(data);
      const itemCount = (data?.items?.length || 0) + (data?.package_items?.length || 0);
      window.dispatchEvent(new CustomEvent("cartUpdated", { detail: itemCount }));
    } catch {
      setMessage("Unable to load cart.");
    }
  }, []);

  useEffect(() => {
    if (isOpen) {
      queueMicrotask(() => {
        void loadCart();
      });
      if (user) {
        setIsLoggedIn(true);
        void getCustomerWallet()
          .then((wallet) => setCustomerWalletBalance(Number(wallet.wallet_balance ?? wallet.balance ?? 0)))
          .catch(() => setCustomerWalletBalance(null));
        setCustomerId(user.id);
        setAllowNoDepositBooking(Boolean(user.allow_booking_without_deposit));
        setGuestName((prev) => prev || user.name || "");
        setGuestPhone((prev) => prev || user.phone || "");
        setGuestEmail((prev) => prev || user.email || "");
      } else {
        setIsLoggedIn(false);
        setCustomerWalletBalance(null);
        setCustomerId(null);
        setAllowNoDepositBooking(false);
      }

      Promise.all([
        getBookingPaymentGateways(),
        getBookingBankAccounts(),
        getBillplzPaymentGatewayOptions({ type: "booking", gateway_group: "online_banking" }),
        getBillplzPaymentGatewayOptions({ type: "booking", gateway_group: "credit_card" }),
        getBookingDepositTncSettings(),
        getPublicBookingStoreLocations(),
      ])
        .then(([gatewayData, bankData, onlineOptions, cardOptions, depositTncSettings, bookingBranches]) => {
          setShowBranchOnItems(bookingBranches.length > 1);
          const activeGateways = gatewayData.filter((g) => g.is_active !== false);
          const normalizedGateways = activeGateways
            .map((gateway) => ({
              ...gateway,
              key: gateway.key === "billplz_fpx" ? "billplz_online_banking" : gateway.key === "billplz_card" ? "billplz_credit_card" : gateway.key,
            }));
          if (process.env.NODE_ENV !== "production") {
            console.info("[Booking CartDrawer] payment gateways response:", gatewayData);
            console.info("[Booking CartDrawer] billplz online options response:", onlineOptions);
            console.info("[Booking CartDrawer] billplz credit options response:", cardOptions);
            console.info("[Booking CartDrawer] payment gateways after normalization:", normalizedGateways);
          }
          setGateways(normalizedGateways as PublicBookingPaymentGateway[]);
          setBankAccounts(bankData || []);
          setOnlineBankingOptions(onlineOptions);
          setSelectedBillplzGatewayOptionId(onlineOptions.find((o) => o.is_default)?.id ?? onlineOptions[0]?.id ?? null);

          const firstMethod = (normalizedGateways.find((g) => g.key === "manual_transfer")?.key || normalizedGateways[0]?.key || "manual_transfer") as "manual_transfer" | "billplz_online_banking" | "billplz_credit_card" | "customer_balance";
          setSelectedPaymentMethod(firstMethod);

          const defaultBank = (bankData || []).find((b) => b.is_default) || (bankData || [])[0] || null;
          setSelectedBankAccountId(defaultBank?.id ?? null);
          setDepositTncEnabled(Boolean(depositTncSettings.booking_deposit_tnc_enabled));
          setDepositTncText(depositTncSettings.booking_deposit_tnc_text);
          setDepositTncImage(depositTncSettings.booking_deposit_tnc_image);
        })
        .catch(() => {
          setShowBranchOnItems(false);
          setGateways([]);
          setBankAccounts([]);
          setDepositTncEnabled(false);
          setDepositTncText("");
          setDepositTncImage(null);
        });
    }
  }, [isOpen, loadCart, user]);

  useEffect(() => {
    if (!isOpen) setDepositTncImagePreviewOpen(false);
  }, [isOpen]);

  useEffect(() => {
    if (!depositTncImagePreviewOpen) return;
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === "Escape") setDepositTncImagePreviewOpen(false);
    };
    window.addEventListener("keydown", onKeyDown);
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    return () => {
      window.removeEventListener("keydown", onKeyDown);
      document.body.style.overflow = prevOverflow;
    };
  }, [depositTncImagePreviewOpen]);

  useEffect(() => {
    if (!isOpen) return;

    const timer = setInterval(async () => {
      if (!cart?.items?.length) return;
      const expired = cart.items.find((item) => secondsLeft(item.expires_at) <= 0);
      if (expired) {
        await removeCartItem(expired.id);
        setMessage("Slot expired and removed from cart");
        await loadCart();
      } else {
        setCart((current) => (current ? { ...current } : current));
      }
    }, 1000);

    return () => clearInterval(timer);
  }, [cart, isOpen, loadCart]);

  const nextExpiryIn = useMemo(() => {
    if (!cart?.next_expiry_at) return null;
    return formatDuration(secondsLeft(cart.next_expiry_at));
  }, [cart]);

  const hasPackageItems = (cart?.package_items?.length || 0) > 0;

  useEffect(() => {
    if (!isOpen || !isLoggedIn || !customerId || !cart?.items?.length) return;

    const loadAvailability = async () => {
      const next: Record<number, number> = {};
      const details: Record<number, PackagePickerAvailability[]> = {};

      try {
        const ownedPackages = await getMyServicePackages();
        const activePackages = (ownedPackages ?? []).filter((pkg) => {
          const status = String(pkg.status ?? "").toLowerCase();
          const expiresAt = pkg.expires_at ? new Date(pkg.expires_at) : null;
          return status === "active" && (!expiresAt || Number.isNaN(expiresAt.getTime()) || expiresAt >= new Date());
        });

        cart.items.forEach((item) => {
          const packageRows: PackagePickerAvailability[] = [];
          const lineMatches = [
            {
              bookingServiceId: item.service_id,
              lineType: "main_service" as const,
              lineIndex: 0,
              lineLabel: item.service_name,
              lineCnLabel: item.service_cn_name ?? null,
            },
            ...(item.selected_options ?? [])
              .filter((opt) => Number(opt.linked_booking_service_id ?? 0) > 0)
              .map((opt, index) => ({
                bookingServiceId: Number(opt.linked_booking_service_id),
                lineType: "addon" as const,
                lineIndex: index,
                lineLabel: opt.label,
                lineCnLabel: opt.cn_label || opt.linked_cn_name || null,
              })),
          ];

          activePackages.forEach((pkg) => {
            (pkg.balances ?? []).forEach((balance) => {
              const remainingQty = Number(balance.remaining_qty ?? 0);
              if (remainingQty <= 0) return;

              lineMatches
                .filter((line) => Number(line.bookingServiceId) === Number(balance.booking_service_id))
                .forEach((line) => {
                  packageRows.push({
                    customer_service_package_id: pkg.id,
                    service_package_id: pkg.service_package?.id,
                    service_package_name: pkg.service_package?.name,
                    booking_service_id: Number(balance.booking_service_id),
                    remaining_qty: remainingQty,
                    expires_at: pkg.expires_at ?? null,
                    line_type: line.lineType,
                    line_index: line.lineIndex,
                    line_label: line.lineLabel,
                    line_cn_label: line.lineCnLabel,
                  });
                });
            });
          });

          details[item.id] = packageRows;
          next[item.id] = packageRows.reduce((sum, row) => sum + Number(row.remaining_qty || 0), 0);
        });
      } catch {
        cart.items.forEach((item) => {
          details[item.id] = [];
          next[item.id] = 0;
        });
      }

      setAvailableMap(next);
      setAvailablePackagesMap(details);
    };

    void loadAvailability();
  }, [cart?.items, customerId, isLoggedIn, isOpen]);

  const onCheckout = async () => {
    if (checkoutInFlightRef.current || isCheckingOut) {
      return;
    }

    checkoutInFlightRef.current = true;
    setIsCheckingOut(true);
    let unlockAfterAttempt = true;

    try {
      setFieldErrors({});
      setMessage(null);
      setUnavailableSlotItemIds([]);

      const nextErrors: Record<string, string> = {};
      const normalizedGuestPhone = normalizeInternationalPhone(guestPhone);
      const normalizedBillingPhone = normalizeInternationalPhone(billingPhone);
      const phonePattern = /^\+?[0-9]{8,15}$/;

      if (!guestName.trim()) {
        nextErrors.guest_name = "Contact name is required.";
      }

      if (!normalizedGuestPhone) {
        nextErrors.guest_phone = "Contact phone is required.";
      } else if (!phonePattern.test(normalizedGuestPhone)) {
        nextErrors.guest_phone = "Please enter a valid phone number (8-15 digits, optional + prefix).";
      }

      const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
      if (!guestEmail.trim()) {
        nextErrors.guest_email = "Contact email is required.";
      } else if (!emailPattern.test(guestEmail.trim())) {
        nextErrors.guest_email = "Please enter a valid email address.";
      }

      if (!billingSameAsContact) {
        if (!billingName.trim()) {
          nextErrors.billing_name = "Billing name is required.";
        }

        if (!normalizedBillingPhone) {
          nextErrors.billing_phone = "Billing phone is required.";
        } else if (!phonePattern.test(normalizedBillingPhone)) {
          nextErrors.billing_phone = "Please enter a valid phone number (8-15 digits, optional + prefix).";
        }

        if (!billingEmail.trim()) {
          nextErrors.billing_email = "Billing email is required.";
        } else if (!emailPattern.test(billingEmail.trim())) {
          nextErrors.billing_email = "Please enter a valid email address.";
        }
      }

      if (Object.keys(nextErrors).length > 0) {
        setFieldErrors(nextErrors);
        setMessage("Please complete the required contact information before checkout.");
        const firstErrorKey = getFirstFieldErrorKey(nextErrors);
        if (firstErrorKey) scrollToField(firstErrorKey);
        return;
      }

      if (!isZeroPayableCheckout && selectedPaymentMethod === "manual_transfer" && !selectedBankAccountId) {
        setMessage("Please select a bank account for manual transfer.");
        scrollToField("bank_account");
        return;
      }
      if (!isZeroPayableCheckout && selectedPaymentMethod === "billplz_online_banking" && !selectedBillplzGatewayOptionId) {
        if (onlineBankingOptions.length > 0) {
          setMessage("Please select an online banking option.");
          scrollToField("online_banking");
          return;
        }
      }

      const checkoutResponse = await checkoutCart(
        {
          store_location_id: cart?.store_location_id ?? undefined,
          guest_name: guestName.trim(),
          guest_phone: normalizedGuestPhone,
          guest_email: guestEmail.trim(),
          billing_same_as_contact: billingSameAsContact,
          billing_name: billingSameAsContact ? guestName.trim() : billingName.trim(),
          billing_phone: billingSameAsContact ? normalizedGuestPhone : normalizedBillingPhone,
          billing_email: billingSameAsContact ? guestEmail.trim() : billingEmail.trim(),
          payment_method: isZeroPayableCheckout ? undefined : selectedPaymentMethod,
          bank_account_id: !isZeroPayableCheckout && selectedPaymentMethod === "manual_transfer" ? (selectedBankAccountId ?? undefined) : undefined,
          billplz_gateway_option_id: !isZeroPayableCheckout && selectedPaymentMethod === "billplz_online_banking" ? (selectedBillplzGatewayOptionId ?? undefined) : undefined,
        },
        { authenticated: isLoggedIn },
      );

      if (process.env.NODE_ENV !== "production") {
        console.info("[Booking CartDrawer] checkout totals verification", {
          booking_item_count: cart?.items?.length ?? 0,
          package_item_count: cart?.package_items?.length ?? 0,
          displayed_total: Number(cart?.package_total ?? 0) + depositDisplay.total,
          displayed_deposit_total: depositDisplay.total,
          displayed_package_total: Number(cart?.package_total ?? 0),
          checkout_response_cart_total: Number(checkoutResponse?.cart_total ?? 0),
          checkout_response_deposit_total: Number(checkoutResponse?.deposit_total ?? 0),
          checkout_response_package_total: Number(checkoutResponse?.package_total ?? 0),
          checkout_response_booking_ids: checkoutResponse?.booking_ids ?? [],
          checkout_response_order_id: checkoutResponse?.order_id ?? null,
          checkout_response_payment_method: checkoutResponse?.payment_method ?? null,
        });
      }

      if (selectedPaymentMethod === "customer_balance" && String(checkoutResponse?.payment_status ?? "").toLowerCase() === "paid") {
        // The header owns the wallet query and will revalidate from the backend.
        window.dispatchEvent(new CustomEvent("walletBalanceUpdated"));
      }

      if (checkoutResponse?.payment_url) {
        unlockAfterAttempt = false;
        window.location.href = checkoutResponse.payment_url;
        return;
      }

      const orderId = checkoutResponse?.order_id;
      const orderNo = checkoutResponse?.order_no;
      const bookingId = checkoutResponse?.booking_ids?.[0];

      // For multi-line booking cart checkout, pay via order whenever an order is returned.
      // This guarantees Billplz amount uses order.grand_total (full cart payable) instead of
      // a single booking deposit amount.
      if (orderId) {
        const isZeroCheckoutResponse = Number(checkoutResponse?.cart_total ?? 0) <= 0 || String(checkoutResponse?.payment_status ?? "").toLowerCase() === "paid";
        if (isZeroCheckoutResponse) {
          onClose();
          const nextParams = new URLSearchParams({
            order_id: String(orderId),
            payment_method: String(checkoutResponse?.payment_method ?? "no_payment_required"),
            provider: "none",
          });
          if (orderNo) {
            nextParams.set("order_no", orderNo);
          }
          savePaymentResultSession({
            order_no: orderNo ?? null,
            order_id: orderId,
            payment_method: String(checkoutResponse?.payment_method ?? "no_payment_required"),
          });
          router.push(`/payment-result?${nextParams.toString()}`);
          return;
        }

        if (selectedPaymentMethod !== "manual_transfer" && selectedPaymentMethod !== "customer_balance") {
          const payResponse = await payPublicOrder(orderId, {
            payment_method: selectedPaymentMethod,
            billplz_gateway_option_id: selectedPaymentMethod === "billplz_online_banking" ? (selectedBillplzGatewayOptionId ?? undefined) : undefined,
          });
          const redirectUrl = payResponse?.redirect_url;
          if (redirectUrl) {
            unlockAfterAttempt = false;
            window.location.href = redirectUrl;
            return;
          }
        }

        onClose();
        const nextParams = new URLSearchParams({
          order_id: String(orderId),
          payment_method: selectedPaymentMethod,
          provider: selectedPaymentMethod === "customer_balance" ? "internal_wallet" : (selectedPaymentMethod === "manual_transfer" ? "manual" : "billplz"),
        });
        if (orderNo) {
          nextParams.set("order_no", orderNo);
        }
        savePaymentResultSession({
          order_no: orderNo ?? null,
          order_id: orderId,
          payment_method: selectedPaymentMethod,
        });
        router.push(`/payment-result?${nextParams.toString()}`);
        return;
      }

      // Fallback for legacy/non-order checkout (e.g. guest flow) where only booking_id exists.
      if (bookingId) {
        const paymentResponse = await payBooking(bookingId, {
          payment_method: selectedPaymentMethod,
          bank_account_id: selectedPaymentMethod === "manual_transfer" ? (selectedBankAccountId ?? undefined) : undefined,
          billplz_gateway_option_id: selectedPaymentMethod === "billplz_online_banking" ? (selectedBillplzGatewayOptionId ?? undefined) : undefined,
        });

        const paymentData = paymentResponse?.data;
        if (paymentData?.payment_url) {
          unlockAfterAttempt = false;
          window.location.href = paymentData.payment_url;
          return;
        }

        onClose();
        const bookingOrderNo = paymentData?.order_no;
        const nextParams = new URLSearchParams({
          order_id: String(paymentData?.order_id ?? bookingId),
          payment_method: String(paymentData?.payment_method ?? selectedPaymentMethod),
          provider: String(paymentData?.provider ?? "manual"),
        });
        if (bookingOrderNo) {
          nextParams.set("order_no", bookingOrderNo);
        }
        savePaymentResultSession({
          order_no: bookingOrderNo ?? null,
          order_id: Number(paymentData?.order_id ?? bookingId) || null,
          payment_method: String(paymentData?.payment_method ?? selectedPaymentMethod),
        });
        router.push(`/payment-result?${nextParams.toString()}`);
        return;
      }

      const hasPackageOnlyCheckout = (checkoutResponse?.owned_package_ids?.length ?? 0) > 0;
      if (hasPackageOnlyCheckout) {
        onClose();
        router.push("/account/packages");
        return;
      }

      setMessage("Unable to create booking payment. Please try again.");
    } catch (err) {
      if (err instanceof ApiError && err.status === 409) {
        const parsedUnavailableIds = parseUnavailableSlotItemIds(err, cart?.items);
        const isSlotUnavailable =
          parsedUnavailableIds.length > 0 ||
          (err.message || "").toLowerCase().includes("no longer available");

        if (isSlotUnavailable) {
          const count = parsedUnavailableIds.length > 0 ? parsedUnavailableIds.length : 1;
          setUnavailableSlotItemIds(parsedUnavailableIds);
          setMessage(slotUnavailableSummaryMessage(count));
          scrollToUnavailableSlots(parsedUnavailableIds);
          return;
        }

        setMessage(err.message || "Checkout failed. Please review your cart and try again.");
        return;
      }
      setMessage(err instanceof Error ? err.message : "Checkout failed. Please review your cart and try again.");
    } finally {
      if (unlockAfterAttempt) {
        checkoutInFlightRef.current = false;
        setIsCheckingOut(false);
      }
    }
  };

  useEffect(() => {
    if (isOpen) {
      document.body.style.overflow = "hidden";
    } else {
      document.body.style.overflow = "";
    }
    return () => {
      document.body.style.overflow = "";
    };
  }, [isOpen]);

  /** Closing the drawer (X, backdrop, or parent) should drop validation + top banners so reopening is clean. */
  useEffect(() => {
    if (!isOpen) {
      setMessage(null);
      setUnavailableSlotItemIds([]);
      setFieldErrors({});
      setPackageActionItemId(null);
      setPackageQtyBusyId(null);
      setPackagePickerItemId(null);
      setPackagePickerBusyId(null);
    }
  }, [isOpen]);

  const paymentOptions = gateways
    .filter((gateway) => ["manual_transfer", "billplz_online_banking", "billplz_credit_card", "customer_balance"].includes(gateway.key))
    .map((gateway) => {
      const payable = Number(cart?.cart_total ?? 0);
      const knownBalance = customerWalletBalance ?? (gateway.wallet_balance != null && gateway.wallet_balance !== "" ? Number(gateway.wallet_balance) : null);
      const disabled = gateway.key === "customer_balance" && knownBalance != null && Number.isFinite(knownBalance) && knownBalance < payable;
      return { key: gateway.key as "manual_transfer" | "billplz_online_banking" | "billplz_credit_card" | "customer_balance", name: gateway.name, disabled };
    });

  const itemCount = (cart?.items?.length || 0) + (cart?.package_items?.length || 0);
  const hasItems = itemCount > 0;
  const isZeroPayableCheckout = Number(cart?.cart_total ?? 0) <= 0;
  const depositDisplay = useMemo(() => {
    const bookingItems = cart?.items ?? [];

    if (bookingItems.length === 0) {
      return {
        total: 0,
        perItem: {} as Record<number, number>,
      };
    }

    const backendTotal = Number(cart?.deposit_total ?? 0);
    const calculatedTotal = bookingItems.reduce((sum, item) => sum + Number(item.deposit_amount ?? 0), 0);
    const total =
      Number.isFinite(backendTotal) && Math.abs(backendTotal - calculatedTotal) < 0.01
        ? backendTotal
        : calculatedTotal;

    const perItem: Record<number, number> = {};
    bookingItems.forEach((item) => {
      perItem[item.id] = Number(item.deposit_amount ?? 0);
    });

    return { total, perItem };
  }, [cart?.deposit_total, cart?.items]);
  const mainDepositTotal = Number.isFinite(Number(cart?.main_deposit_total))
    ? Number(cart?.main_deposit_total ?? 0)
    : (cart?.items ?? []).reduce((sum, item) => sum + Number(item.main_deposit_amount ?? 0), 0);
  const addonDepositTotal = Number.isFinite(Number(cart?.addon_deposit_total))
    ? Number(cart?.addon_deposit_total ?? 0)
    : (cart?.items ?? []).reduce((sum, item) => sum + Number(item.addon_deposit_amount ?? 0), 0);

  const paymentSummaryDisplay = useMemo(() => {
    const bookingItems = cart?.items ?? [];
    const originalMain = bookingItems.reduce((sum, item) => {
      const hasMainPackage = (item.package_claims ?? []).some(
        (claim) => ["reserved", "consumed"].includes(String(claim.status)) && Number(claim.booking_service_id) === Number(item.service_id),
      );
      return sum + (hasMainPackage ? Number(item.reference_main_deposit ?? item.main_deposit_amount ?? 0) : Number(item.main_deposit_amount ?? 0));
    }, 0);
    const originalAddon = bookingItems.reduce((sum, item) => {
      return sum + (item.selected_options ?? []).reduce((optionSum, opt) => {
        const matchedAddon = (item.addon_deposit_items ?? []).find((addon) => Number(addon.id) === Number(opt.id));
        const isCovered = Boolean(matchedAddon?.package_claim);
        const original = Number(opt.linked_deposit_amount ?? opt.extra_price ?? matchedAddon?.deposit_contribution ?? 0);
        return optionSum + (isCovered ? original : Number(matchedAddon?.deposit_contribution ?? 0));
      }, 0);
    }, 0);
    const currentMain = mainDepositTotal;
    const currentAddon = addonDepositTotal;
    const packageCovered = Math.max(0, originalMain + originalAddon - currentMain - currentAddon);

    return {
      originalMain,
      originalAddon,
      packageCovered,
      totalDue: Number(cart?.package_total ?? 0) + depositDisplay.total,
    };
  }, [addonDepositTotal, cart?.items, cart?.package_total, depositDisplay.total, mainDepositTotal]);

  const estimatedPayLaterTotal = useMemo(() => {
    return (cart?.items ?? []).reduce((sum, item) => {
      const listed = Number(item.listed_service_price ?? 0);
      const addonMenu = Number(item.addon_price ?? 0);
      const menuTotal = listed + addonMenu;
      if (menuTotal <= 0) return sum;
      const lineDep = Number(depositDisplay.perItem[item.id] ?? item.deposit_amount ?? 0);
      return sum + Math.max(0, menuTotal - lineDep);
    }, 0);
  }, [cart?.items, depositDisplay]);


  const resolvePackageName = (row: ServicePackageAvailability): string => {
    const extended = row as ServicePackageAvailability & {
      package_name?: string | null;
      customer_service_package?: { service_package?: { name?: string | null } | null } | null;
      service_package?: { name?: string | null } | null;
    };
    return (
      extended.service_package_name ||
      extended.package_name ||
      extended.customer_service_package?.service_package?.name ||
      extended.service_package?.name ||
      `Package #${row.customer_service_package_id}`
    );
  };

  const formatPackageExpiry = (expiresAt?: string | null): string | null => {
    if (!expiresAt) return null;
    const date = new Date(expiresAt);
    if (Number.isNaN(date.getTime())) return null;
    return date.toLocaleDateString("en-MY", { day: "numeric", month: "short", year: "numeric", timeZone: TZ });
  };

  const applyPackageClaim = async (item: BookingCart["items"][number], selectedPackage?: PackagePickerAvailability) => {
    setPackagePickerBusyId(item.id);
    setPackageActionItemId(item.id);
    setMessage(null);
    try {
      await redeemServicePackage({
        customer_id: customerId || 0,
        booking_service_id: selectedPackage?.booking_service_id ?? item.service_id,
        source: "BOOKING",
        source_ref_id: item.id,
        used_qty: 1,
        ...(selectedPackage ? { customer_service_package_id: selectedPackage.customer_service_package_id } : {}),
      });
      if (selectedPackage) {
        setClaimedPackageNames((prev) => ({ ...prev, [item.id]: resolvePackageName(selectedPackage) }));
      }
      await loadCart();
    } catch (error) {
      setMessage(error instanceof Error ? error.message : "Unable to apply package to this slot.");
    } finally {
      setPackagePickerBusyId(null);
      setPackageActionItemId(null);
    }
  };

  const releasePackageClaim = async (itemId: number, usageId?: number) => {
    setPackagePickerBusyId(itemId);
    setPackageActionItemId(itemId);
    setMessage(null);
    try {
      const updated = await releaseBookingCartPackageClaim(itemId, usageId);
      setCart(updated);
      setClaimedPackageNames((prev) => {
        const next = { ...prev };
        delete next[itemId];
        return next;
      });
      const count = (updated?.items?.length || 0) + (updated?.package_items?.length || 0);
      window.dispatchEvent(new CustomEvent("cartUpdated", { detail: count }));
    } catch (error) {
      setMessage(error instanceof Error ? error.message : "Unable to remove package from this slot.");
    } finally {
      setPackagePickerBusyId(null);
      setPackageActionItemId(null);
    }
  };

  const handlePhotoUpload = async (itemId: number, files: FileList | null) => {
    if (!files || files.length === 0) return;
    const arr = Array.from(files);
    if (arr.some((file) => !file.type.startsWith("image/"))) {
      setMessage("Only image files are allowed.");
      return;
    }
    if (arr.some((file) => file.size > 5 * 1024 * 1024)) {
      setMessage("Each photo must be 5MB or smaller.");
      return;
    }
    const existingCount = (cart?.items ?? []).find((item) => item.id === itemId)?.photos?.length ?? 0;
    const remaining = Math.max(0, 3 - existingCount);
    if (remaining <= 0) {
      setMessage("You can upload up to 3 photos only.");
      return;
    }
    const accepted = arr.slice(0, remaining);
    setPhotoBusyItemId(itemId);
    try {
      const compressImageToFile = async (file: File) => {
        const sourceBitmap = await createImageBitmap(file);
        const srcW = sourceBitmap.width;
        const srcH = sourceBitmap.height;
        const maxLongEdge = 1600;
        const longEdge = Math.max(srcW, srcH);
        const scale = longEdge > maxLongEdge ? maxLongEdge / longEdge : 1;
        const targetW = Math.max(1, Math.round(srcW * scale));
        const targetH = Math.max(1, Math.round(srcH * scale));

        const canvas = document.createElement("canvas");
        canvas.width = targetW;
        canvas.height = targetH;
        const ctx = canvas.getContext("2d");
        if (!ctx) {
          sourceBitmap.close();
          return file;
        }
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = "high";
        ctx.drawImage(sourceBitmap, 0, 0, targetW, targetH);
        sourceBitmap.close();

        const preferWebp = (() => {
          try {
            return canvas.toDataURL("image/webp").startsWith("data:image/webp");
          } catch {
            return false;
          }
        })();
        const outType = preferWebp ? "image/webp" : "image/jpeg";
        const quality = 0.78;

        const blob: Blob | null = await new Promise((resolve) => {
          canvas.toBlob((b) => resolve(b), outType, quality);
        });
        if (!blob) return file;

        const ext = outType === "image/webp" ? "webp" : "jpg";
        const nextName = file.name.replace(/\.[^/.]+$/, "") + `.${ext}`;
        return new File([blob], nextName, { type: outType, lastModified: Date.now() });
      };

      const processedFiles = await Promise.all(accepted.map((file) => compressImageToFile(file)));
      const updatedCart = await uploadBookingCartItemPhotos(itemId, processedFiles);
      setCart(updatedCart);
    } catch (error) {
      setMessage(error instanceof Error ? error.message : "Failed to upload photos.");
    } finally {
      setPhotoBusyItemId(null);
    }
  };

  const handlePhotoRemove = async (itemId: number, photoId: number) => {
    setPhotoBusyItemId(itemId);
    try {
      const updatedCart = await removeBookingCartItemPhoto(itemId, photoId);
      setCart(updatedCart);
    } catch (error) {
      setMessage(error instanceof Error ? error.message : "Failed to remove photo.");
    } finally {
      setPhotoBusyItemId(null);
    }
  };

  return (
    <>
      {isOpen ? (
        <div
          className="fixed inset-0 z-50 bg-[var(--foreground)]/20 backdrop-blur-[6px] transition-opacity"
          onClick={onClose}
          aria-hidden="true"
        />
      ) : null}

      <div
        className={`fixed right-0 top-0 z-[51] flex h-full w-full max-w-xl flex-col border-l border-[var(--card-border)] bg-[var(--card)] shadow-[-16px_0_48px_-20px_rgba(60,36,50,0.22)] ring-1 ring-black/[0.04] transition-transform duration-300 ease-out sm:rounded-l-3xl ${
          isOpen ? "translate-x-0" : "translate-x-full pointer-events-none"
        }`}
        aria-hidden={!isOpen}
      >
        <div className="h-1 shrink-0 bg-gradient-to-r from-[var(--accent)] via-[var(--accent-strong)] to-[var(--accent-stronger)] sm:rounded-tl-3xl" />

        <header className="flex shrink-0 items-start justify-between gap-4 border-b border-[var(--card-border)] bg-[var(--card)] px-5 pb-4 pt-5 sm:px-6">
          <div>
            <p className="text-[11px] font-semibold uppercase tracking-[0.2em] text-[var(--accent-strong)]">Checkout</p>
            <h2 className="font-[var(--font-heading)] text-xl font-semibold tracking-tight text-[var(--foreground)] sm:text-2xl">
              Booking cart
            </h2>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-[var(--text-muted)] transition-colors hover:bg-[var(--muted)] hover:text-[var(--foreground)]"
            aria-label="Close cart"
          >
            <i className="fa-solid fa-xmark text-lg" />
          </button>
        </header>

        <div ref={scrollContainerRef} className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 py-5 sm:px-6">
          {message ? (
            <div
              className="mb-5 rounded-2xl border border-[var(--status-warning-border)] bg-[var(--status-warning-bg)] px-4 py-3 text-sm text-[var(--status-warning-text)]"
              role="status"
            >
              {message}
            </div>
          ) : null}

          {!hasItems ? (
            <p className="mb-3 text-xs leading-relaxed text-[var(--text-muted)] sm:text-sm">
              Review slots and packages here before you pay your deposit.
            </p>
          ) : (
            <p className="mb-3 text-xs leading-relaxed text-[var(--text-muted)] sm:text-sm">
              Double-check your appointment time, then complete payment below.
            </p>
          )}
          {allowNoDepositBooking ? (
            <div className="mb-4 rounded-xl border border-[var(--status-success-border)] bg-[var(--status-success-bg)] px-3 py-2 text-xs text-[var(--status-success)]">
              Deposit waived for this member. Booking deposit is not required for checkout.
            </div>
          ) : null}
          {/* {isZeroPayableCheckout ? (
            <div className="mb-4 rounded-xl border border-[var(--status-success-border)] bg-[var(--status-success-bg)] px-3 py-2 text-xs text-[var(--status-success)]">
              No payment required for this booking but still need comfirm .
            </div>
          ) : null} */}

          <div className="space-y-2">
            {cart?.items?.map((item) => {
              const { timeRange } = formatSlotRange(item.start_at, item.end_at);
              const dateShort = new Date(item.start_at).toLocaleDateString("en-MY", {
                weekday: "short",
                day: "numeric",
                month: "short",
                timeZone: TZ,
              });
              const sec = secondsLeft(item.expires_at);
              const urgent = sec > 0 && sec < 120;
              const premium = isPremiumService(item.service_type);
              const pkgBal = availableMap[item.id] ?? 0;
              const activePackageClaims = (item.package_claims ?? []).filter((claim) => ["reserved", "consumed"].includes(String(claim.status)));
              const availablePackageRows = availablePackagesMap[item.id] ?? [];
              const mainPackageClaim = activePackageClaims.find((claim) => Number(claim.booking_service_id) === Number(item.service_id));
              const claimPackageName = mainPackageClaim?.package_name ?? claimedPackageNames[item.id] ?? (availablePackageRows.find((row) => row.line_type === "main_service") ? resolvePackageName(availablePackageRows.find((row) => row.line_type === "main_service")!) : "Selected package");
              const packageApplied = Boolean(mainPackageClaim) || item.package_covers_main_service === true;
              const canUnclaimPackage = mainPackageClaim?.status === "reserved";
              const refMain = Number(item.reference_main_deposit ?? 0);
              const mainDep = Number(item.main_deposit_amount ?? 0);
              const addonDep = Number(item.addon_deposit_amount ?? 0);
              const hasAddons = (item.selected_options?.length || 0) > 0;
              const lineDeposit = Number(depositDisplay.perItem[item.id] ?? item.deposit_amount ?? 0);
              const itemIsRange = item.price_mode === 'range' && item.price_range_min != null && item.price_range_max != null;
              const menuListedTotal = Number(item.listed_service_price ?? 0) + Number(item.addon_price ?? 0);
              const payLaterLine = menuListedTotal > 0 ? Math.max(0, menuListedTotal - lineDeposit) : null;
              const payLaterRangeMin = itemIsRange ? Math.max(0, Number(item.price_range_min) + Number(item.addon_price ?? 0) - lineDeposit) : null;
              const payLaterRangeMax = itemIsRange ? Math.max(0, Number(item.price_range_max) + Number(item.addon_price ?? 0) - lineDeposit) : null;
              const isSlotUnavailable = unavailableSlotItemIdSet.has(item.id);

              return (
                <article
                  key={item.id}
                  ref={(el) => {
                    cartItemRefs.current[item.id] = el;
                  }}
                  className={`rounded-xl border bg-[var(--card)] px-3 py-2.5 shadow-sm ${
                    isSlotUnavailable
                      ? "border-[var(--status-error)] bg-[var(--status-error-bg)] ring-1 ring-[var(--status-error)]/25"
                      : premium
                      ? "border-[var(--accent-strong)]/40 border-l-[3px] border-l-[var(--accent-strong)]"
                      : "border-[var(--card-border)]"
                  }`}
                >
                  {isSlotUnavailable ? (
                    <div className="mb-2 flex items-start gap-2 rounded-lg border border-[var(--status-error-border)] bg-[var(--card)]/90 px-2.5 py-2 text-[11px] font-medium text-[var(--status-error)]">
                      <i className="fa-solid fa-circle-exclamation mt-0.5 text-[10px]" aria-hidden />
                      <span>{SLOT_ITEM_UNAVAILABLE_MESSAGE}</span>
                    </div>
                  ) : null}
                  <div className="flex flex-wrap items-start justify-between gap-x-2 gap-y-1">
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-1.5">
                        <div className="min-w-0"><h3 className="text-sm font-semibold leading-tight text-[var(--foreground)]">{item.service_name}</h3>{item.service_cn_name ? <p className="mt-0.5 text-xs leading-tight text-[var(--text-muted)]">{item.service_cn_name}</p> : null}</div>
                        <span
                          className={`inline-flex shrink-0 items-center gap-0.5 rounded px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide ${
                            premium
                              ? "bg-[var(--accent-strong)] text-white"
                              : "border border-[var(--card-border)] bg-[var(--muted)]/60 text-[var(--text-muted)]"
                          }`}
                          title={premium ? "Premium tier" : "Standard tier"}
                        >
                          {premium ? <i className="fa-solid fa-crown text-[8px]" aria-hidden /> : null}
                          {premium ? "Premium" : "Std"}
                        </span>
                        {/* {isLoggedIn && pkgBal > 0 ? (
                          <span className="text-[9px] font-semibold uppercase tracking-wide text-[var(--text-muted)]" title="Uses left on your packages for this service">
                            Pkg bal. {pkgBal}
                          </span>
                        ) : null} */}
                      </div>
                      <p className="mt-0.5 text-[11px] text-[var(--text-muted)]">{item.staff_name}</p>
                      {showBranchOnItems && cart?.store_location?.name ? (
                        <p className="mt-0.5 flex items-center gap-1 text-[11px] text-[var(--text-muted)]">
                          <i className="fa-solid fa-location-dot text-[9px] text-[var(--accent-strong)]" aria-hidden />
                          <span>{cart.store_location.name}</span>
                        </p>
                      ) : null}
                      <p className="mt-1 text-[11px] leading-snug text-[var(--foreground)]">
                        <span className="font-medium tabular-nums">{timeRange}</span>
                        <span className="text-[var(--text-muted)]"> · {dateShort}</span>
                      </p>
                    </div>
                    <div className="shrink-0 pt-0.5">
                      <span
                        className={`inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-[10px] font-semibold tabular-nums ${
                          urgent ? "bg-[var(--status-error-bg)] text-[var(--status-error)]" : "bg-[var(--muted)]/80 text-[var(--foreground)]"
                        }`}
                      >
                        <i className={`fa-regular fa-clock text-[9px] ${urgent ? "" : "text-[var(--accent-strong)]"}`} aria-hidden />
                        {formatDuration(sec)} left
                      </span>
                    </div>
                  </div>

                  <div className="mt-2 rounded-lg border border-[var(--card-border)] bg-[var(--muted)]/35 p-2.5">
                    <p className="text-[10px] font-semibold uppercase tracking-wide text-[var(--text-muted)]">Deposits</p>
                    <div className="mt-2 space-y-2 text-[11px]">
                      {packageApplied ? (
                        <div className="flex flex-wrap items-start justify-between gap-2 border-b border-[var(--card-border)]/80 pb-2">
                          <div className="min-w-0">
                            <div><p className="font-medium text-[var(--foreground)]">{item.service_name}</p>{item.service_cn_name ? <p className="mt-0.5 text-[10px] text-[var(--text-muted)]">{item.service_cn_name}</p> : null}</div>
                            <p className="mt-1 text-[10px] text-[var(--status-success)]">Included in your package (main service)</p>
                            <p className="mt-1 inline-flex items-center gap-1 rounded-full bg-[var(--status-success-bg)] px-2 py-0.5 text-[9px] font-bold uppercase tracking-wide text-[var(--status-success)]">
                              <span>[PKG]</span> {claimPackageName}
                            </p>
                          </div>
                          <div className="shrink-0 text-right">
                            {refMain > 0 ? (
                              <span className="mr-1 tabular-nums text-[var(--text-muted)] line-through decoration-[var(--text-muted)]/80">
                                RM {refMain.toFixed(2)}
                              </span>
                            ) : null}
                            <span className="font-semibold tabular-nums text-[var(--status-success)]">RM {mainDep.toFixed(2)}</span>
                          </div>
                        </div>
                      ) : (
                        <div className="flex justify-between gap-2 border-b border-[var(--card-border)]/80 pb-2">
                          <span className="text-[var(--text-muted)]">Main service</span>
                          <span className="font-semibold tabular-nums text-[var(--foreground)]">RM {mainDep.toFixed(2)}</span>
                        </div>
                      )}

                      {hasAddons ? (
                        <div className="space-y-1.5">
                          <p className="text-[10px] font-semibold uppercase tracking-wide text-[var(--text-muted)]">Add-ons</p>
                          {item.selected_options?.map((opt) => {
                            const matchedAddon = (item.addon_deposit_items ?? []).find((addon) => Number(addon.id) === Number(opt.id));
                            const addonPart = Number(matchedAddon?.deposit_contribution ?? 0);
                            return (
                              <div key={opt.id} className="flex justify-between gap-2 pl-1">
                                <span className="text-[var(--foreground)]">
                                  <span className="text-[var(--text-muted)]">+</span> {opt.label}
                                  {(opt.cn_label || opt.linked_cn_name) ? <span className="block pl-3 text-[10px] text-[var(--text-muted)]">{opt.cn_label || opt.linked_cn_name}</span> : null}
                                  {matchedAddon?.package_claim ? (
                                    <span className="mt-1 block pl-3 text-[9px] font-bold uppercase tracking-wide text-[var(--status-success)]">[PKG] {matchedAddon.package_claim.package_name}</span>
                                  ) : null}
                                </span>
                                <span className="shrink-0 text-right font-semibold tabular-nums text-[var(--foreground)]">
                                  {matchedAddon?.package_claim ? (
                                    <>
                                      <span className="mr-1 text-[var(--text-muted)] line-through">RM {Number(opt.linked_deposit_amount ?? opt.extra_price ?? addonPart).toFixed(2)}</span>
                                      <span className="text-[var(--status-success)]">RM {addonPart.toFixed(2)}</span>
                                    </>
                                  ) : (
                                    <>RM {addonPart.toFixed(2)}</>
                                  )}
                                </span>
                              </div>
                            );
                          })}
                        </div>
                      ) : null}

                      {packageApplied && hasAddons && addonDep > 0 ? (
                        <p className="text-[10px] leading-snug text-[var(--text-muted)]">
                          Your package covers the <strong className="font-medium text-[var(--foreground)]">main service</strong> only. Add-on deposits above are still due at checkout.
                        </p>
                      ) : null}

                      <div className="mt-2 flex items-baseline justify-between gap-3 border-t border-[var(--card-border)] pt-2">
                        <span className="text-[9px] font-semibold uppercase tracking-wide text-[var(--text-muted)]">Total deposit</span>
                        <span className="text-sm font-semibold tabular-nums text-[var(--accent-strong)]">RM {lineDeposit.toFixed(2)}</span>
                      </div>

                      {/* {(payLaterLine !== null || itemIsRange) ? (
                        <div
                          className="mt-2 space-y-1 rounded-lg border border-[var(--status-success-border)] bg-[var(--status-success-bg)] px-2.5 py-2 ring-1 ring-[var(--status-success)]/10"
                          role="note"
                        >
                          <div className="flex items-baseline justify-between gap-2">
                            <span className="text-[10px] font-semibold uppercase tracking-wide text-[var(--status-success)]">
                              Total (Pay later)
                            </span>
                            <span className="text-sm font-semibold tabular-nums text-[var(--status-success)]">
                              {itemIsRange && payLaterRangeMin != null && payLaterRangeMax != null
                                ? `RM ${payLaterRangeMin.toFixed(2)} - ${payLaterRangeMax.toFixed(2)}`
                                : `RM ${(payLaterLine ?? 0).toFixed(2)}`}
                            </span>
                          </div>
                          <p className="text-[9px] leading-snug text-[var(--status-success)]/90">
                              Pay after your service at the salon
                          </p>
                        </div>
                      ) : null} */}
                    </div>
                  </div>

                  {item.allow_photo_upload ? (
                    <div className="mt-2 rounded-lg border border-[var(--card-border)] bg-[var(--muted)]/30 p-2.5">
                      <div className="flex items-center justify-between gap-2">
                        <p className="text-[10px] font-semibold uppercase tracking-wide text-[var(--text-muted)]">Reference photos</p>
                        <span className="text-[10px] font-semibold text-[var(--text-muted)]">{(item.photos?.length ?? 0)}/3</span>
                      </div>
                      <input
                        id={`cart-photo-input-${item.id}`}
                        type="file"
                        accept="image/*"
                        multiple
                        className="hidden"
                        disabled={photoBusyItemId === item.id || (item.photos?.length ?? 0) >= 3}
                        onChange={(event) => {
                          void handlePhotoUpload(item.id, event.target.files);
                          event.currentTarget.value = "";
                        }}
                      />

                      <div className="mt-2 flex snap-x snap-mandatory gap-3 overflow-x-auto pb-1 [-webkit-overflow-scrolling:touch] sm:grid sm:grid-cols-3 sm:gap-2 sm:overflow-visible sm:pb-0">
                        {Array.from({ length: 3 }).map((_, index) => {
                          const photo = item.photos?.[index] ?? null;
                          const isEmpty = !photo;
                          return (
                            <button
                              key={index}
                              type="button"
                              className={[
                                "group relative aspect-square shrink-0 overflow-hidden rounded-xl border-2 border-dashed transition-all duration-200 max-sm:snap-center",
                                "w-[42vw] min-w-[10rem] max-w-[13rem] sm:min-w-0 sm:w-auto sm:max-w-none",
                                isEmpty
                                  ? "border-[var(--card-border)] bg-[var(--muted)]/10 hover:bg-[var(--muted)]/20"
                                  : "border-[var(--card-border)] bg-[var(--card)] shadow-sm hover:shadow-md",
                              ].join(" ")}
                              onClick={() => {
                                if (isEmpty && (item.photos?.length ?? 0) < 3 && photoBusyItemId !== item.id) {
                                  const input = document.getElementById(`cart-photo-input-${item.id}`) as HTMLInputElement | null;
                                  input?.click();
                                }
                              }}
                              disabled={photoBusyItemId === item.id}
                              aria-label={isEmpty ? "Click to upload" : `Photo ${index + 1}`}
                            >
                              {isEmpty ? (
                                <div className="flex h-full w-full flex-col items-center justify-center p-2 text-center">
                                  <div className="mb-1.5 flex h-8 w-8 items-center justify-center rounded-full bg-[var(--muted)]/40 group-hover:bg-[var(--muted)]/60 transition">
                                    <i className="fa-solid fa-cloud-arrow-up text-[var(--text-muted)] text-sm" aria-hidden />
                                  </div>
                                  <span className="text-[10px] font-medium text-[var(--text-muted)]">Click to upload</span>
                                </div>
                              ) : (
                                <>
                                  <a
                                    href={photo.file_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="relative block h-full w-full overflow-hidden bg-[var(--card)]"
                                    onClick={(e) => e.stopPropagation()}
                                  >
                                    <img
                                      src={photo.file_url}
                                      alt={photo.original_name || "Reference photo"}
                                      className="h-full w-full object-cover sm:object-contain"
                                    />
                                  </a>
                                  <button
                                    type="button"
                                    onClick={(e) => {
                                      e.stopPropagation();
                                      void handlePhotoRemove(item.id, photo.id);
                                    }}
                                    disabled={photoBusyItemId === item.id}
                                    className="absolute right-1 top-1 inline-flex h-6 w-6 items-center justify-center rounded-full bg-black/60 text-white disabled:opacity-50"
                                    aria-label={`Remove ${photo.original_name || "photo"}`}
                                  >
                                    <i className="fa-solid fa-xmark text-[10px]" />
                                  </button>
                                </>
                              )}
                            </button>
                          );
                        })}
                      </div>
                    </div>
                  ) : null}

                  <div className="mt-2 rounded-lg border border-[var(--card-border)] bg-[var(--muted)]/30 p-2.5">
                    <p className="text-[10px] font-semibold uppercase tracking-wide text-[var(--text-muted)]">Remarks</p>
                    {item.customer_remarks ? (
                      <p className="mt-2 whitespace-pre-wrap text-[11px] text-[var(--foreground)]">{item.customer_remarks}</p>
                    ) : (
                      <p className="mt-2 text-[10px] text-[var(--text-muted)]">No remarks provided.</p>
                    )}
                  </div>

                  {isLoggedIn ? (
                    <div className="mt-2 flex flex-wrap gap-1.5">
                      {(canUnclaimPackage || pkgBal > 0 || packageApplied || activePackageClaims.length > 0) ? (
                        <button
                          type="button"
                          disabled={packageActionItemId === item.id}
                          className={`rounded-full border-2 px-2.5 py-1 text-[10px] font-semibold tracking-wide disabled:opacity-50 ${
                            packageApplied
                              ? "border-[var(--status-warning-border)] bg-[var(--status-warning-bg)] text-[var(--status-warning-text)]"
                              : "border-[var(--accent-strong)] bg-[var(--accent-strong)] text-white"
                          }`}
                          onClick={() => setPackagePickerItemId(item.id)}
                        >
                          {packageActionItemId === item.id ? "…" : packageApplied ? "Manage Package" : "Claim Package"}
                        </button>
                      ) : null}

                      <button
                        type="button"
                        className="rounded-full border border-[var(--card-border)] px-2.5 py-1 text-[10px] font-semibold text-[var(--text-muted)] active:bg-[var(--status-error-bg)]"
                        onClick={async () => {
                          const updatedCart = await removeCartItem(item.id);
                          setCart(updatedCart);
                          const count = (updatedCart?.items?.length || 0) + (updatedCart?.package_items?.length || 0);
                          window.dispatchEvent(new CustomEvent("cartUpdated", { detail: count }));
                        }}
                      >
                        Remove
                      </button>
                    </div>
                  ) : (
                    <div className="mt-2">
                      <button
                        type="button"
                        className="rounded-full border border-[var(--card-border)] px-2.5 py-1 text-[10px] font-semibold text-[var(--text-muted)] active:bg-[var(--status-error-bg)]"
                        onClick={async () => {
                          const updatedCart = await removeCartItem(item.id);
                          setCart(updatedCart);
                          const count = (updatedCart?.items?.length || 0) + (updatedCart?.package_items?.length || 0);
                          window.dispatchEvent(new CustomEvent("cartUpdated", { detail: count }));
                        }}
                      >
                        Remove
                      </button>
                    </div>
                  )}
                </article>
              );
            })}

            {cart?.package_items?.map((pkg) => {
              const qtyBusy = packageQtyBusyId === pkg.id;
              const syncCartCount = (updated: BookingCart) => {
                setCart(updated);
                const count = (updated?.items?.length || 0) + (updated?.package_items?.length || 0);
                window.dispatchEvent(new CustomEvent("cartUpdated", { detail: count }));
              };
              return (
                <article
                  key={`pkg-${pkg.id}`}
                  className="rounded-xl border border-[var(--card-border)] bg-[var(--card)] px-3 py-2.5 shadow-sm"
                >
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0 flex-1">
                      <h3 className="truncate text-sm font-semibold leading-tight text-[var(--foreground)]" title={pkg.package_name}>
                        {pkg.package_name}
                      </h3>
                      {/* <p className="mt-0.5 text-[11px] text-[var(--text-muted)]">RM {pkg.unit_price.toFixed(2)} each</p> */}
                    </div>
                    <p className="shrink-0 text-right text-sm font-semibold tabular-nums text-[var(--accent-strong)]">
                      RM {pkg.line_total.toFixed(2)}
                    </p>
                  </div>
                  <div className="mt-2.5 flex items-center justify-between gap-2">
                    <div className="flex w-fit items-center gap-1.5 rounded-lg border border-[var(--card-border)] bg-[var(--muted)]/50 p-1">
                      <button
                        type="button"
                        title={pkg.qty <= 1 ? "Remove package" : "Decrease quantity"}
                        disabled={qtyBusy}
                        onClick={async () => {
                          if (pkg.qty <= 1) {
                            setPackageQtyBusyId(pkg.id);
                            setMessage(null);
                            try {
                              const updatedCart = await removePackageCartItem(pkg.id);
                              syncCartCount(updatedCart);
                            } catch (err) {
                              setMessage(err instanceof Error ? err.message : "Unable to remove package.");
                            } finally {
                              setPackageQtyBusyId(null);
                            }
                            return;
                          }
                          setPackageQtyBusyId(pkg.id);
                          setMessage(null);
                          try {
                            const updatedCart = await updateBookingPackageCartItemQty(pkg.id, pkg.qty - 1);
                            syncCartCount(updatedCart);
                          } catch (err) {
                            setMessage(err instanceof Error ? err.message : "Unable to update quantity.");
                          } finally {
                            setPackageQtyBusyId(null);
                          }
                        }}
                        className="flex h-7 w-7 items-center justify-center rounded-md border border-[var(--card-border)] bg-[var(--card)] text-sm font-bold text-[var(--foreground)] transition-colors hover:border-[var(--accent)] hover:bg-[var(--muted)]/60 active:scale-95 disabled:cursor-not-allowed disabled:opacity-50"
                      >
                        −
                      </button>
                      <span className="min-w-[2rem] text-center text-sm font-semibold tabular-nums text-[var(--foreground)]">
                        {qtyBusy ? "…" : pkg.qty}
                      </span>
                      <button
                        type="button"
                        title="Increase quantity"
                        disabled={qtyBusy || pkg.qty >= 10}
                        onClick={async () => {
                          setPackageQtyBusyId(pkg.id);
                          setMessage(null);
                          try {
                            const updatedCart = await updateBookingPackageCartItemQty(pkg.id, pkg.qty + 1);
                            syncCartCount(updatedCart);
                          } catch (err) {
                            setMessage(err instanceof Error ? err.message : "Unable to update quantity.");
                          } finally {
                            setPackageQtyBusyId(null);
                          }
                        }}
                        className="flex h-7 w-7 items-center justify-center rounded-md border border-[var(--card-border)] bg-[var(--card)] text-sm font-bold text-[var(--foreground)] transition-colors hover:border-[var(--accent)] hover:bg-[var(--muted)]/60 active:scale-95 disabled:cursor-not-allowed disabled:opacity-40"
                      >
                        +
                      </button>
                    </div>
                    <button
                      type="button"
                      disabled={qtyBusy}
                      className="shrink-0 rounded-full border border-[var(--card-border)] px-2.5 py-1 text-[10px] font-semibold text-[var(--text-muted)] transition-colors hover:text-[var(--foreground)] active:bg-[var(--status-error-bg)] disabled:opacity-50"
                      onClick={async () => {
                        setPackageQtyBusyId(pkg.id);
                        setMessage(null);
                        try {
                          const updatedCart = await removePackageCartItem(pkg.id);
                          syncCartCount(updatedCart);
                        } catch (err) {
                          setMessage(err instanceof Error ? err.message : "Unable to remove package.");
                        } finally {
                          setPackageQtyBusyId(null);
                        }
                      }}
                    >
                      Remove
                    </button>
                  </div>
                </article>
              );
            })}

            {!hasItems ? (
              <div className="rounded-2xl border-2 border-dashed border-[var(--card-border)] bg-[var(--background)]/40 px-6 py-10 text-center">
                <span className="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-[var(--muted)] text-2xl text-[var(--accent-strong)]">
                  <i className="fa-solid fa-bag-shopping" aria-hidden />
                </span>
                <p className="mt-4 font-[var(--font-heading)] text-lg font-semibold text-[var(--foreground)]">Your cart is empty</p>
                <p className="mt-2 text-sm text-[var(--text-muted)]">Pick a service and time slot to see it here.</p>
                <Link
                  href="/booking"
                  onClick={onClose}
                  className="mt-6 inline-flex items-center justify-center gap-2 rounded-full bg-[var(--accent-strong)] px-6 py-3 text-sm font-semibold text-white shadow-md transition-all hover:bg-[var(--accent-stronger)] hover:shadow-lg"
                >
                  <i className="fa-solid fa-arrow-right text-xs" aria-hidden />
                  Browse services
                </Link>
              </div>
            ) : null}
          </div>

          {hasItems ? (
            <div className="mt-8 space-y-5 rounded-2xl border border-[var(--card-border)] bg-[var(--background)]/50 p-5 ring-1 ring-black/[0.03] sm:p-6">
              {!isLoggedIn && hasPackageItems ? (
                <p className="rounded-xl border border-[var(--status-warning-border)] bg-[var(--status-warning-bg)] px-3 py-2 text-sm text-[var(--status-warning-text)]">
                  Please log in first to checkout package items.
                </p>
              ) : null}

              {(depositTncEnabled && depositTncImage) || depositTncText ? (
                <div className="space-y-3">
                  {depositTncText ? (
                    <p className="text-sm text-[var(--text-muted)]">{depositTncText}</p>
                  ) : null}
                  {depositTncEnabled && depositTncImage ? (
                    <button
                      type="button"
                      onClick={() => setDepositTncImagePreviewOpen(true)}
                      className="group relative min-w-0 w-full overflow-hidden rounded-xl border border-[var(--card-border)] bg-[var(--surface)] p-2 text-left transition hover:border-[var(--accent)]/35 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent-strong)]"
                      aria-label="View deposit terms image larger"
                    >
                      <img
                        src={depositTncImage}
                        alt="Booking deposit terms and conditions"
                        className="mx-auto block h-auto w-full max-w-full max-h-[min(52dvh,24rem)] cursor-zoom-in rounded-lg object-contain transition group-hover:opacity-95 sm:max-h-96"
                      />
                      {/* <span className="pointer-events-none absolute bottom-2 right-2 rounded-full bg-[var(--foreground)]/70 px-2.5 py-1 text-[10px] font-medium text-white backdrop-blur-sm">
                        Tap to enlarge
                      </span> */}
                    </button>
                  ) : null}
                </div>
              ) : null}

              <div>
                <p className="mb-3 text-xs font-semibold uppercase tracking-wider text-[var(--text-muted)]">
                  {isLoggedIn ? "Contact details" : "Guest details"}
                </p>
                <div className="grid gap-3">
                  <div ref={(el) => { fieldRefs.current.guest_name = el; }}>
                    <input
                      value={guestName}
                      onChange={(e) => {
                        setGuestName(e.target.value);
                        setFieldErrors((prev) => ({ ...prev, guest_name: "" }));
                      }}
                      className="w-full rounded-xl border border-[var(--input-border)] bg-[var(--input-bg)] px-4 py-3 text-sm outline-none ring-[var(--ring)] transition-shadow focus:ring-2"
                      placeholder="Name *"
                    />
                    {fieldErrors.guest_name ? <p className="mt-1 text-xs text-[var(--status-error)]">{fieldErrors.guest_name}</p> : null}
                  </div>
                  <div ref={(el) => { fieldRefs.current.guest_phone = el; }}>
                    <InternationalPhoneInput
                      value={guestPhone}
                      onChange={(phone) => {
                        setGuestPhone(phone);
                        setFieldErrors((prev) => ({ ...prev, guest_phone: "" }));
                      }}
                      placeholder="Phone *"
                      required
                      error={Boolean(fieldErrors.guest_phone)}
                    />
                    {fieldErrors.guest_phone ? <p className="mt-1 text-xs text-[var(--status-error)]">{fieldErrors.guest_phone}</p> : null}
                  </div>
                  <div ref={(el) => { fieldRefs.current.guest_email = el; }}>
                  <input
                    type="email"
                    value={guestEmail}
                    onChange={(e) => {
                      setGuestEmail(e.target.value);
                      setFieldErrors((prev) => ({ ...prev, guest_email: "" }));
                    }}
                    className="w-full rounded-xl border border-[var(--input-border)] bg-[var(--input-bg)] px-4 py-3 text-sm outline-none ring-[var(--ring)] transition-shadow focus:ring-2"
                    placeholder="Email *"
                  />
                  {fieldErrors.guest_email ? <p className="mt-1 text-xs text-[var(--status-error)]">{fieldErrors.guest_email}</p> : null}
                  </div>
                </div>
              </div>

              <div>
                <p className="mb-3 text-xs font-semibold uppercase tracking-wider text-[var(--text-muted)]">Billing contact</p>
                <label className="mb-3 flex items-center gap-2 text-sm text-[var(--foreground)]">
                  <input
                    type="checkbox"
                    className="h-4 w-4 accent-[var(--accent-strong)]"
                    checked={billingSameAsContact}
                    onChange={(e) => setBillingSameAsContact(e.target.checked)}
                  />
                  <span>Same as Shipping Address</span>
                </label>

                {billingSameAsContact ? (
                  <div className="rounded-xl border border-[var(--card-border)] bg-[var(--card)] px-4 py-3 text-sm text-[var(--text-muted)]">
                    Billing contact will use your contact details above.
                  </div>
                ) : (
                  <div className="grid gap-3">
                    <div ref={(el) => { fieldRefs.current.billing_name = el; }}>
                      <input
                        value={billingName}
                        onChange={(e) => {
                          setBillingName(e.target.value);
                          setFieldErrors((prev) => ({ ...prev, billing_name: "" }));
                        }}
                        className="w-full rounded-xl border border-[var(--input-border)] bg-[var(--input-bg)] px-4 py-3 text-sm outline-none ring-[var(--ring)] transition-shadow focus:ring-2"
                        placeholder="Billing Name *"
                      />
                      {fieldErrors.billing_name ? <p className="mt-1 text-xs text-[var(--status-error)]">{fieldErrors.billing_name}</p> : null}
                    </div>
                    <div ref={(el) => { fieldRefs.current.billing_phone = el; }}>
                      <InternationalPhoneInput
                        value={billingPhone}
                        onChange={(phone) => {
                          setBillingPhone(phone);
                          setFieldErrors((prev) => ({ ...prev, billing_phone: "" }));
                        }}
                        placeholder="Billing Phone *"
                        required
                        error={Boolean(fieldErrors.billing_phone)}
                      />
                      {fieldErrors.billing_phone ? <p className="mt-1 text-xs text-[var(--status-error)]">{fieldErrors.billing_phone}</p> : null}
                    </div>
                    <div ref={(el) => { fieldRefs.current.billing_email = el; }}>
                    <input
                      type="email"
                      value={billingEmail}
                      onChange={(e) => {
                        setBillingEmail(e.target.value);
                        setFieldErrors((prev) => ({ ...prev, billing_email: "" }));
                      }}
                      className="w-full rounded-xl border border-[var(--input-border)] bg-[var(--input-bg)] px-4 py-3 text-sm outline-none ring-[var(--ring)] transition-shadow focus:ring-2"
                      placeholder="Billing Email *"
                    />
                    {fieldErrors.billing_email ? <p className="mt-1 text-xs text-[var(--status-error)]">{fieldErrors.billing_email}</p> : null}
                    </div>
                  </div>
                )}
              </div>

              {!isZeroPayableCheckout ? (
                <div>
                  <p className="mb-3 text-xs font-semibold uppercase tracking-wider text-[var(--text-muted)]">Payment method</p>
                  <div className="space-y-2">
                    {paymentOptions.map((option) => (
                      <label
                        key={option.key}
                        className={`flex cursor-pointer items-center gap-3 rounded-xl border-2 px-4 py-3 text-sm font-medium transition-all ${
                          selectedPaymentMethod === option.key
                            ? "border-[var(--accent-strong)] bg-[var(--muted)]/60 shadow-sm ring-2 ring-[var(--accent)]/25"
                            : "border-[var(--card-border)] bg-[var(--card)] hover:border-[var(--accent)]/50"
                        }`}
                      >
                        <input
                          type="radio"
                          name="booking_payment_method"
                          className="h-4 w-4 accent-[var(--accent-strong)]"
                          checked={selectedPaymentMethod === option.key}
                          onChange={() => setSelectedPaymentMethod(option.key)}
                          disabled={option.disabled}
                        />
                        <span className="text-[var(--foreground)]">{option.name}{option.disabled ? " (Insufficient balance)" : ""}</span>
                      </label>
                    ))}
                  </div>
                </div>
              ) : null}

              {!isZeroPayableCheckout && selectedPaymentMethod === "manual_transfer" ? (
                <div ref={(el) => { fieldRefs.current.bank_account = el; }}>
                  <p className="mb-3 text-xs font-semibold uppercase tracking-wider text-[var(--text-muted)]">Bank account</p>
                  <div className="space-y-2">
                    {bankAccounts.map((account) => (
                      <label
                        key={account.id}
                        className={`block cursor-pointer rounded-xl border-2 p-4 text-sm transition-all ${
                          selectedBankAccountId === account.id
                            ? "border-[var(--accent-strong)] bg-[var(--muted)]/40 ring-2 ring-[var(--accent)]/20"
                            : "border-[var(--card-border)] bg-[var(--card)] hover:border-[var(--accent)]/40"
                        }`}
                      >
                        <div className="flex gap-3">
                          <input
                            type="radio"
                            name="booking_bank_account"
                            className="mt-1 h-4 w-4 shrink-0 accent-[var(--accent-strong)]"
                            checked={selectedBankAccountId === account.id}
                            onChange={() => setSelectedBankAccountId(account.id)}
                          />
                          <div className="min-w-0 flex-1">
                            <p className="font-[var(--font-heading)] font-semibold text-[var(--foreground)]">
                              {account.label || account.bank_name}
                            </p>
                            <p className="text-[var(--text-muted)]">{account.bank_name}</p>
                            <p className="mt-1 text-xs text-[var(--text-muted)]">
                              {account.account_name} · {account.account_number}
                            </p>
                            {/* {account.logo_url ? (
                              <img src={account.logo_url} alt={account.bank_name} className="mt-3 h-8 w-auto object-contain" />
                            ) : null} */}
                            {account.qr_image_url ? (
                              <img
                                src={account.qr_image_url}
                                alt={`${account.bank_name} QR`}
                                width={BANK_QR_IMAGE_WIDTH}
                                height={BANK_QR_IMAGE_HEIGHT}
                                className={bankQrImageCompactClass}
                              />
                            ) : null}
                            {account.instructions ? (
                              <p className="mt-3 text-xs leading-relaxed text-[var(--text-muted)]">{account.instructions}</p>
                            ) : null}
                          </div>
                        </div>
                      </label>
                    ))}
                  </div>
                </div>
              ) : null}

              {!isZeroPayableCheckout && selectedPaymentMethod === "billplz_online_banking" ? (
                <div ref={(el) => { fieldRefs.current.online_banking = el; }}>
                  <p className="mb-3 text-xs font-semibold uppercase tracking-wider text-[var(--text-muted)]">Online Banking</p>
                  {onlineBankingOptions.length === 0 ? (
                    <p className="rounded-xl border border-[var(--card-border)] bg-[var(--card)] px-4 py-3 text-sm text-[var(--text-muted)]">
                      No banks configured yet. We&apos;ll continue with Billplz generic online banking flow.
                    </p>
                  ) : (
                    <div className="space-y-2">
                      {onlineBankingOptions.map((option) => (
                        <label
                          key={option.id}
                          className={`flex cursor-pointer items-center gap-3 rounded-xl border-2 px-4 py-3 text-sm transition-all ${
                            selectedBillplzGatewayOptionId === option.id
                              ? "border-[var(--accent-strong)] bg-[var(--muted)]/40 ring-2 ring-[var(--accent)]/20"
                              : "border-[var(--card-border)] bg-[var(--card)] hover:border-[var(--accent)]/40"
                          }`}
                        >
                          <input
                            type="radio"
                            name="booking_billplz_online_option"
                            className="h-4 w-4 accent-[var(--accent-strong)]"
                            checked={selectedBillplzGatewayOptionId === option.id}
                            onChange={() => setSelectedBillplzGatewayOptionId(option.id)}
                          />
                          {option.logo_url ? (
                            <img src={option.logo_url} alt={option.name} className="h-7 w-7 shrink-0 object-contain" />
                          ) : (
                            <span
                              className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg border border-[var(--card-border)] bg-[var(--muted)]/30 text-[11px] font-semibold text-[var(--text-muted)]"
                              aria-hidden
                            >
                              {option.name.trim().charAt(0).toUpperCase() || "?"}
                            </span>
                          )}
                          <span className="text-[var(--foreground)]">{option.name}</span>
                        </label>
                      ))}
                    </div>
                  )}
                </div>
              ) : null}

              <div className="overflow-hidden rounded-xl border border-[var(--card-border)] bg-[var(--card)]">
                <button
                  type="button"
                  onClick={() => setPaymentSummaryOpen((prev) => !prev)}
                  className="flex w-full items-center justify-between gap-3 px-4 py-3 text-left transition hover:bg-[var(--muted)]/30"
                  aria-expanded={paymentSummaryOpen}
                >
                  <span className="text-[10px] font-semibold uppercase tracking-wide text-[var(--text-muted)]">Payment summary</span>
                  <span className="flex items-center gap-2">
                    {!paymentSummaryOpen ? (
                      <span className="font-[var(--font-heading)] text-sm font-semibold tabular-nums text-[var(--accent-strong)]">
                        RM {paymentSummaryDisplay.totalDue.toFixed(2)}
                      </span>
                    ) : null}
                    <i
                      className={`fa-solid fa-chevron-down text-[10px] text-[var(--text-muted)] transition-transform ${paymentSummaryOpen ? "rotate-180" : ""}`}
                      aria-hidden
                    />
                  </span>
                </button>
                {paymentSummaryOpen ? (
                  <div className="space-y-3 border-t border-[var(--card-border)] px-4 pb-4 pt-3">
                    {paymentSummaryDisplay.originalMain > 0 ? (
                      <div className="flex justify-between text-sm">
                        <span className="text-[var(--text-muted)]">Main service deposit</span>
                        <span className="font-medium tabular-nums text-[var(--foreground)]">RM {paymentSummaryDisplay.originalMain.toFixed(2)}</span>
                      </div>
                    ) : null}
                    {paymentSummaryDisplay.originalAddon > 0 ? (
                      <div className="flex justify-between text-sm">
                        <span className="text-[var(--text-muted)]">Add-on deposit</span>
                        <span className="font-medium tabular-nums text-[var(--foreground)]">RM {paymentSummaryDisplay.originalAddon.toFixed(2)}</span>
                      </div>
                    ) : null}
                    {paymentSummaryDisplay.packageCovered > 0 ? (
                      <div className="flex justify-between text-sm">
                        <span className="text-[var(--status-success)]">Package Covered</span>
                        <span className="font-semibold tabular-nums text-[var(--status-success)]">-RM {paymentSummaryDisplay.packageCovered.toFixed(2)}</span>
                      </div>
                    ) : null}
                    {Number(cart?.package_total ?? 0) > 0 ? (
                      <div className="flex justify-between text-sm">
                        <span className="text-[var(--text-muted)]">Packages</span>
                        <span className="font-medium tabular-nums text-[var(--foreground)]">RM {Number(cart?.package_total ?? 0).toFixed(2)}</span>
                      </div>
                    ) : null}
                    {/* {estimatedPayLaterTotal > 0 ? (
                      <div
                        className="flex justify-between gap-3 rounded-lg border border-[var(--status-success-border)] bg-[var(--status-success-bg)] px-3 py-2.5 text-sm ring-1 ring-[var(--status-success)]/10"
                        role="note"
                      >
                        <span className="font-medium text-[var(--status-success)]">Total (Pay later)</span>
                        <span className="shrink-0 font-semibold tabular-nums text-[var(--status-success)]">
                          RM {estimatedPayLaterTotal.toFixed(2)}
                        </span>
                      </div>
                    ) : null} */}
                    <div className="border-t border-[var(--card-border)] pt-3">
                      <div className="flex items-baseline justify-between gap-2">
                        <div className="min-w-0">
                          <span className="font-[var(--font-heading)] text-base font-semibold text-[var(--foreground)]">Total</span>
                          <p className="mt-0.5 text-[10px] leading-snug text-[var(--text-muted)]">Total due now</p>
                        </div>
                        <span className="shrink-0 font-[var(--font-heading)] text-xl font-semibold tabular-nums text-[var(--accent-strong)]">
                          RM {paymentSummaryDisplay.totalDue.toFixed(2)}
                        </span>
                      </div>
                      {nextExpiryIn ? (
                        <p className="mt-3 border-t border-[var(--card-border)] pt-3 text-xs text-[var(--text-muted)]">
                          Next hold expires in <span className="font-semibold tabular-nums text-[var(--status-warning)]">{nextExpiryIn}</span>
                        </p>
                      ) : null}
                    </div>
                  </div>
                ) : null}
              </div>

              <button
                type="button"
                onClick={onCheckout}
                disabled={isCheckingOut || !hasItems || (!isLoggedIn && hasPackageItems)}
                className="flex w-full items-center justify-center gap-2 rounded-full bg-[var(--accent-strong)] px-6 py-3.5 text-sm font-semibold text-white shadow-md transition-all hover:bg-[var(--accent-stronger)] hover:shadow-lg disabled:pointer-events-none disabled:opacity-40"
              >
                <i className="fa-solid fa-lock text-xs opacity-90" aria-hidden />
                {isCheckingOut
                  ? "Processing…"
                  : isZeroPayableCheckout
                    ? "Confirm booking"
                    : "Proceed to payment"}
              </button>
            </div>
          ) : null}
        </div>
      </div>

      {packagePickerItemId ? (() => {
        const item = cart?.items?.find((row) => row.id === packagePickerItemId);
        if (!item) return null;
        const rows = availablePackagesMap[item.id] ?? [];
        const activeClaims = (item.package_claims ?? []).filter((claim) => ["reserved", "consumed"].includes(String(claim.status)));

        return (
          <div className="fixed inset-0 z-[60] flex items-end justify-center bg-black/55 p-0 backdrop-blur-sm sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-label="Apply Package">
            <div className="absolute inset-0" onClick={() => setPackagePickerItemId(null)} aria-hidden />
            <div className="relative z-[61] flex max-h-[92dvh] w-full max-w-2xl flex-col overflow-hidden rounded-t-3xl border border-[var(--card-border)] bg-[var(--card)] shadow-2xl sm:rounded-3xl">
              <div className="shrink-0 border-b border-[var(--card-border)] bg-gradient-to-r from-[var(--muted)] via-[var(--card)] to-[var(--muted)] px-5 py-4">
                <div className="flex items-start justify-between gap-3">
                  <div>
                    <p className="text-[11px] font-semibold uppercase tracking-[0.2em] text-[var(--accent-strong)]">Apply Package</p>
                    <h3 className="mt-1 font-[var(--font-heading)] text-lg font-semibold text-[var(--foreground)]">{item.service_name}</h3>
                    <p className="mt-1 text-xs text-[var(--text-muted)]">Tick each main service or add-on line to claim. Untick to remove that line only.</p>
                  </div>
                  <button type="button" onClick={() => setPackagePickerItemId(null)} className="flex h-9 w-9 items-center justify-center rounded-full text-[var(--text-muted)] hover:bg-[var(--muted)]" aria-label="Close package picker">
                    <i className="fa-solid fa-xmark" />
                  </button>
                </div>
              </div>

              <div className="min-h-0 flex-1 overflow-y-auto px-5 py-4">
                {rows.length === 0 && activeClaims.length === 0 ? (
                  <div className="rounded-2xl border border-[var(--card-border)] bg-[var(--muted)]/30 px-4 py-8 text-center">
                    <p className="text-sm font-semibold text-[var(--foreground)]">No available package balance</p>
                    <p className="mt-1 text-xs text-[var(--text-muted)]">No active package with remaining quantity matches this booking line.</p>
                  </div>
                ) : null}

                <div className="space-y-3">
                  {rows.map((row) => {
                    const remaining = Number(row.remaining_qty ?? 0);
                    const matchingClaim = activeClaims.find((claim) => Number(claim.booking_service_id) === Number(row.booking_service_id));
                    const checkedHere = matchingClaim && Number(matchingClaim.customer_service_package_id) === Number(row.customer_service_package_id);
                    const checkedElsewhere = Boolean(matchingClaim && !checkedHere);
                    const canApply = remaining > 0 && !matchingClaim;
                    const canToggle = Boolean(checkedHere && matchingClaim?.status === "reserved") || canApply;
                    const expiryLabel = formatPackageExpiry(row.expires_at);
                    const name = resolvePackageName(row);
                    return (
                      <button
                        key={`${row.line_type}-${row.line_index}-${row.customer_service_package_id}-${row.booking_service_id}`}
                        type="button"
                        disabled={!canToggle || packagePickerBusyId === item.id}
                        onClick={() => {
                          if (checkedHere && matchingClaim?.status === "reserved") {
                            void releasePackageClaim(item.id, matchingClaim.usage_id);
                            return;
                          }
                          if (canApply) void applyPackageClaim(item, row);
                        }}
                        className={`flex w-full items-center gap-3 rounded-2xl border px-4 py-3 text-left transition disabled:cursor-not-allowed ${checkedHere ? "border-[var(--accent-strong)] bg-[var(--status-success-bg)]" : canApply ? "border-[var(--card-border)] bg-[var(--card)] hover:border-[var(--accent-strong)] hover:bg-[var(--muted)]/30" : "border-[var(--card-border)] bg-[var(--muted)]/30 opacity-65"}`}
                      >
                        <span className={`flex h-5 w-5 shrink-0 items-center justify-center rounded-md border-2 ${checkedHere ? "border-[var(--accent-strong)] bg-[var(--accent-strong)] text-white" : canApply ? "border-[var(--accent-strong)] bg-white" : "border-[var(--card-border)] bg-[var(--muted)]"}`}>
                          {checkedHere ? <i className="fa-solid fa-check text-[10px]" /> : null}
                        </span>
                        <span className="min-w-0 flex-1">
                          <span className="block text-sm font-semibold text-[var(--foreground)]">{name}</span>
                          <span className="block text-xs text-[var(--text-muted)]">{row.line_type === "addon" ? "Add-on" : "Main service"}: {row.line_label}{row.line_cn_label ? ` · ${row.line_cn_label}` : ""}</span>
                          <span className="mt-1 inline-flex flex-wrap items-center gap-2 text-[10px] font-semibold uppercase tracking-wide">
                            <span className={remaining > 0 ? "text-[var(--status-success)]" : "text-[var(--status-error)]"}>{remaining > 0 ? `${remaining} remaining` : "No balance"}</span>
                            <span className={checkedHere || canApply ? "text-[var(--status-success)]" : "text-[var(--text-muted)]"}>{checkedHere ? "Claimed for this visit" : checkedElsewhere ? "Selected in another package" : canApply ? "Can apply to this booking line" : "Cannot apply"}</span>
                            <span className="text-[var(--accent-strong)]">Current visit</span>
                          </span>
                          {expiryLabel ? <span className="mt-1 block text-[10px] text-[var(--text-muted)]">Expires {expiryLabel}</span> : null}
                        </span>
                      </button>
                    );
                  })}
                </div>
              </div>
              <div className="shrink-0 border-t border-[var(--card-border)] bg-[var(--muted)]/30 px-5 py-3 text-right">
                <button type="button" onClick={() => setPackagePickerItemId(null)} className="rounded-full bg-[var(--accent-strong)] px-5 py-2 text-xs font-semibold text-white">Confirm</button>
              </div>
            </div>
          </div>
        );
      })() : null}

      {depositTncImagePreviewOpen && depositTncImage ? (
        <div
          className="fixed inset-0 z-[60] flex items-center justify-center bg-black/75 p-4 backdrop-blur-sm"
          role="dialog"
          aria-modal="true"
          aria-label="Deposit terms preview"
          onClick={() => setDepositTncImagePreviewOpen(false)}
        >
          <button
            type="button"
            onClick={() => setDepositTncImagePreviewOpen(false)}
            className="absolute right-4 top-4 z-[61] inline-flex h-10 w-10 items-center justify-center rounded-full bg-white/90 text-lg font-medium text-[var(--foreground)] shadow-md transition hover:bg-white"
            aria-label="Close preview"
          >
            <span aria-hidden>✕</span>
          </button>
          <div
            className="max-h-[90vh] max-w-[min(100%,56rem)] overflow-auto rounded-xl border border-white/15 bg-black/20 p-2 shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <img
              src={depositTncImage}
              alt="Booking deposit terms and conditions (enlarged)"
              className="mx-auto block h-auto max-h-[85vh] w-full max-w-full object-contain"
            />
          </div>
        </div>
      ) : null}
    </>
  );
}
