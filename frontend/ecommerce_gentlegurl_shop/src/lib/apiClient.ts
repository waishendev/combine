import { getOrCreateSessionToken, setSessionToken } from "./sessionToken";

export type LoyaltyTier = {
  code: string;
  name: string;
  multiplier: number;
  product_discount_percent: number;
  min_spend: number;
  badge_image_url: string | null;
};

export type LoyaltySpending = {
  window_months: number;
  total_spent: number;
  current_tier_min_spend: number;
  next_tier: {
    code: string;
    name: string;
    min_spend: number;
    badge_image_url: string | null;
  } | null;
  amount_to_next_tier: number;
  progress_percent: number;
  tier_review_at: string | null;
  days_remaining: number | null;
};

export type LoyaltySummary = {
  customer_id: number;
  current_tier: LoyaltyTier;
  points: {
    total_earned: number;
    total_redeemed: number;
    total_expired: number;
    available: number;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    expiring_soon: any[];
  };
  spending: LoyaltySpending;
};

export type LoyaltyReward = {
  id: number;
  title: string;
  description?: string | null;
  type: string;
  points_required: number;
  product_id?: number | null;
  voucher_id?: number | null;
  is_active?: boolean;
  sort_order?: number | null;
  thumbnail?: string | null;
  image_url?: string | null;
  remaining?: number | null;
  is_available?: boolean;
  product?: {
    id: number;
    name: string;
    slug?: string | null;
    image_url?: string | null;
    stock?: number | null;
  } | null;
  voucher_code?: string | null;
  voucher?: {
    code: string;
    type: string;
    value: number;
    min_order_amount?: number | string | null;
    max_discount_amount?: number | string | null;
    start_at?: string | null;
    end_at?: string | null;
    usage_limit_total?: number | null;
    usage_limit_per_customer?: number | null;
    max_uses?: number | null;
    max_uses_per_customer?: number | null;
    is_reward_only?: boolean;
  } | null;
};

export type LoyaltyHistoryEntry = {
  id: number;
  customer_id: number;
  type: "earn" | "redeem" | "expire" | "adjust" | string;
  points_change: number;
  source_type?: string | null;
  source_id?: number | null;
  meta?: unknown;
  created_at: string;
  updated_at?: string;
};

export type LoyaltyHistoryResponse = {
  items: LoyaltyHistoryEntry[];
  pagination: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
};

export type CustomerProfile = {
  id: number;
  name: string;
  email: string;
  phone: string;
  avatar: string | null;
  gender: string | null;
  date_of_birth: string | null;
  tier: string;
};

export type CustomerProfileWithAddresses = CustomerProfile & {
  addresses: CustomerAddress[];
};

export type CustomerAddress = {
  id: number;
  label: string | null;
  type: "billing" | "shipping";
  name: string;
  phone: string;
  line1: string;
  line2: string | null;
  city: string;
  state: string | null;
  postcode: string | null;
  country: string;
  is_default: boolean;
};

export type AccountOverview = {
  profile: CustomerProfile;
  loyalty: LoyaltySummary;
  addresses: CustomerAddress[];
};

export type Customer = CustomerProfile;

export type CartItem = {
  id: number;
  product_id: number;
  product_variant_id?: number | null;
  product_type?: string | null;
  name: string;
  cn_name?: string | null;
  sku?: string | null;
  variant_name?: string | null;
  variant_cn_name?: string | null;
  variant_sku?: string | null;
  product_image?: string | null;
  product_stock?: number | null;
  available_variants?: Array<{
    id: number;
    name: string;
    cn_name?: string | null;
    sku?: string | null;
    price?: number | string | null;
    stock?: number | null;
    derived_available_qty?: number | null;
    track_stock?: boolean | null;
    is_active?: boolean | null;
    is_bundle?: boolean | null;
    image_url?: string | null;
  }>;
  unit_price: string;
  quantity: number;
  line_total: string;
  is_reward?: boolean;
  reward_redemption_id?: number | null;
  locked?: boolean;
  product?: {
    slug?: string;
    cover_image_url?: string | null;
    images?: { image_path: string; is_main?: boolean; sort_order?: number | null }[];
    media?: { type?: string; url?: string | null; sort_order?: number | null }[];
  };
};

export type CartResponse = {
  items: CartItem[];
  subtotal: string;
  discount_total: string;
  shipping_fee: string;
  grand_total: string;
  session_token?: string | null;
};

export type WishlistItem = {
  id?: number;
  product_id?: number;
  slug?: string;
  product_slug?: string;
  name?: string;
  product_name?: string;
  price?: number | string;
  product_price?: number | string;
  image?: string | null;
  thumbnail?: string | null;
  created_at?: string;
  product?: {
    id?: number;
    slug?: string;
    name?: string;
    price?: number | string;
    cover_image_url?: string | null;
    images?: { image_path?: string; sort_order?: number | null }[];
    media?: { type?: string; url?: string | null; sort_order?: number | null }[];
    thumbnail?: string | null;
  };
};

export type CheckoutPreviewVoucher = {
  id: number;
  code: string;
  discount_amount: number;
  eligible_subtotal?: number | string | null;
  type: string;
  value: number;
  customer_voucher_id?: number | null;
  applied?: boolean;
  display_scope_text?: string | null;
  message?: string | null;
};

export type CheckoutPreviewResponse = {
  items: {
    product_id: number;
    name: string;
    sku?: string | null;
    quantity: number;
    unit_price: number | string;
    line_total: number | string;
    is_reward?: boolean;
    reward_redemption_id?: number | null;
    locked?: boolean;
    cover_image_url?: string | null;
  }[];
  subtotal: number | string;
  discount_total: number | string;
  shipping_fee: number | string;
  grand_total: number | string;
  shipping?: {
    zone?: string | null;
    label?: string | null;
    fee?: number | string;
    is_free?: boolean;
    free_shipping_min_order_amount?: number | null;
  } | null;
  voucher?: CheckoutPreviewVoucher | null;
  voucher_error?: string | null;
  voucher_valid?: boolean;
  voucher_message?: string | null;
};

export type PublicBankAccount = {
  id: number;
  bank_name: string;
  account_name: string;
  account_no: string;
  account_number?: string;
  branch: string | null;
  logo_url: string | null;
  qr_image_url: string | null;
  label?: string | null;
  swift_code?: string | null;
  is_default?: boolean;
  instructions?: string | null;
};

export type PublicPaymentGateway = {
  id: number;
  key: string;
  category?: "external_gateway" | "manual" | "internal_wallet";
  wallet_balance?: string | number;
  name: string;
  is_active: boolean;
  is_default: boolean;
  allow_checkout?: boolean;
  config?: Record<string, unknown> | null;
};

export type BillplzPaymentGatewayOption = {
  id: number;
  name: string;
  code: string;
  logo_url?: string | null;
  is_default?: boolean;
  sort_order?: number;
};

export type CustomerVoucher = {
  id: number;
  status: "active" | "used" | "expired" | string;
  claimed_at?: string | null;
  used_at?: string | null;
  expires_at?: string | null;
  voucher?: {
    id: number;
    code: string;
    type: string;
    value: number;
    min_order_amount?: number | string | null;
    max_discount_amount?: number | string | null;
    start_at?: string | null;
    end_at?: string | null;
    scope_type?: string | null;
  } | null;
};

export type PublicVoucherDetail = {
  id: number;
  code: string;
  type: string;
  value: number | string;
  min_order_amount?: number | string | null;
  max_discount_amount?: number | string | null;
  start_at?: string | null;
  end_at?: string | null;
  scope_type?: string | null;
  products?: Array<{ id: number; name?: string | null; sku?: string | null }>;
  categories?: Array<{ id: number; name?: string | null }>;
};

export type PageReview = {
  id: number;
  store_location_id: number;
  customer_id?: number | null;
  name: string;
  email?: string | null;
  rating: number;
  title?: string | null;
  body: string;
  created_at?: string;
  updated_at?: string;
  photos?: ReviewPhoto[];
};

export type PageReviewList = {
  items: PageReview[];
  pagination: {
    page: number;
    per_page: number;
    total: number;
  };
};

export type PageReviewSetting = {
  enabled: boolean;
};

export type ReviewPhoto = {
  id: number;
  review_id: number;
  file_path: string;
  file_url?: string | null;
};

export type StoreLocationImage = {
  id: number;
  store_location_id: number;
  image_path: string;
  image_url?: string | null;
  sort_order?: number;
};

type HttpMethod = "GET" | "POST" | "PUT" | "PATCH" | "DELETE";

type ApiRequestOptions = RequestInit & {
  jsonBody?: unknown;
  includeSessionToken?: boolean;
};

export type ApiError = Error & { status?: number; data?: unknown };

async function apiRequest<T>(path: string, method: HttpMethod, options: ApiRequestOptions = {}): Promise<T> {
  const url = new URL(
    `/api/proxy${path.startsWith("/") ? "" : "/"}${path}`,
    typeof window !== "undefined" ? window.location.origin : "http://localhost",
  );

  const { includeSessionToken, jsonBody: initialJsonBody, ...requestInit } = options;
  const headers: Record<string, string> = {
    ...(requestInit.headers as Record<string, string> || {}),
  };

  // Let backend generate correct email links (verify/reset) for this frontend.
  headers["X-Workspace"] = headers["X-Workspace"] ?? "ecommerce";

  const isGetRequest = method === "GET";
  let body: BodyInit | undefined = requestInit.body as BodyInit | undefined;
  let jsonBody = initialJsonBody;

  if (includeSessionToken) {
    const token = getOrCreateSessionToken();
    if (token) {
      const shouldUseQuery =
        isGetRequest || (method === "DELETE" && jsonBody === undefined && body === undefined);
      if (shouldUseQuery) {
        url.searchParams.set("session_token", token);
      } else if (jsonBody && typeof jsonBody === "object" && !Array.isArray(jsonBody)) {
        jsonBody = { ...(jsonBody as Record<string, unknown>), session_token: token };
      } else if (body instanceof FormData) {
        body.append("session_token", token);
      } else if (jsonBody === undefined) {
        jsonBody = { session_token: token };
      }
    }
  }

  if (jsonBody !== undefined) {
    headers["Content-Type"] = "application/json";
    body = JSON.stringify(jsonBody);
  }

  const response = await fetch(url.toString(), {
    method,
    headers,
    credentials: "include",
    ...requestInit,
    body,
  });

  if (!response.ok) {
    const text = await response.text();
    let parsed: unknown = text;

    try {
      parsed = text ? JSON.parse(text) : text;
    } catch {
      // keep original text
    }

    const payload =
      parsed && typeof parsed === "object" && !Array.isArray(parsed)
        ? (parsed as Record<string, unknown>)
        : null;
    const apiMessage =
      (typeof payload?.message === "string" && payload.message.trim()) ||
      (typeof payload?.error === "string" && payload.error.trim()) ||
      (typeof parsed === "string" && parsed.trim()) ||
      `API error ${response.status}`;

    const error: ApiError = new Error(apiMessage);
    error.status = response.status;
    error.data = parsed;

    throw error;
  }

  return response.json() as Promise<T>;
}

export function get<T>(path: string, options?: ApiRequestOptions) {
  return apiRequest<T>(path, "GET", options);
}

export function post<T>(path: string, jsonBody?: unknown, options?: ApiRequestOptions) {
  return apiRequest<T>(path, "POST", { ...options, jsonBody });
}

export function put<T>(path: string, jsonBody?: unknown, options?: ApiRequestOptions) {
  return apiRequest<T>(path, "PUT", { ...options, jsonBody });
}

export function patch<T>(path: string, jsonBody?: unknown, options?: ApiRequestOptions) {
  return apiRequest<T>(path, "PATCH", { ...options, jsonBody });
}

export function del<T>(path: string, options?: ApiRequestOptions) {
  return apiRequest<T>(path, "DELETE", options);
}

export async function getCustomerProfile() {
  return get<{ data: CustomerProfileWithAddresses }>("/public/auth/profile");
}

export type UpdateCustomerProfilePayload = Partial<{
  name: string;
  phone: string | null;
  gender: string | null;
  date_of_birth: string | null;
  photo: File | null;
}>;

export async function updateCustomerProfile(payload: UpdateCustomerProfilePayload) {
  const hasPhoto = payload.photo != null;

  if (hasPhoto) {
    const formData = new FormData();
    formData.append("_method", "PUT");

    if (payload.name !== undefined) {
      formData.append("name", payload.name);
    }

    if (payload.phone !== undefined) {
      formData.append("phone", payload.phone ?? "");
    }

    if (payload.gender !== undefined) {
      formData.append("gender", payload.gender ?? "");
    }

    formData.append("photo", payload.photo as File);

    return apiRequest<{ data: CustomerProfileWithAddresses }>("/public/auth/profile", "POST", {
      body: formData,
    });
  }

  const jsonBody: Record<string, string | null> = {};

  if (payload.name !== undefined) {
    jsonBody.name = payload.name;
  }

  if (payload.phone !== undefined) {
    jsonBody.phone = payload.phone;
  }

  if (payload.gender !== undefined) {
    jsonBody.gender = payload.gender;
  }

  return put<{ data: CustomerProfileWithAddresses }>("/public/auth/profile", jsonBody);
}

export async function changeCustomerPassword(payload: {
  current_password: string;
  password: string;
  password_confirmation: string;
  type: string;
}) {
  return put<{ data: CustomerProfileWithAddresses }>("/public/auth/password", payload);
}

export type AddressPayload = {
  label?: string | null;
  type: "billing" | "shipping";
  name: string;
  phone: string;
  line1: string;
  line2?: string | null;
  city: string;
  state?: string | null;
  postcode?: string | null;
  country: string;
  is_default?: boolean;
};

export async function getCustomerAddresses() {
  return get<{ data: CustomerAddress[] }>("/public/auth/addresses");
}

export async function createCustomerAddress(payload: AddressPayload) {
  return post<{ data: CustomerAddress }>("/public/auth/addresses", payload);
}

export async function updateCustomerAddress(id: number, payload: AddressPayload) {
  return put<{ data: CustomerAddress }>(`/public/auth/addresses/${id}`, payload);
}

export async function deleteCustomerAddress(id: number) {
  return del<{ data: null }>(`/public/auth/addresses/${id}`);
}

export async function makeDefaultCustomerAddress(id: number) {
  return put<{ data: CustomerAddress }>(`/public/auth/addresses/${id}/default`);
}

export async function loginCustomer(payload: { email: string; password: string }) {
  return post<{ success: boolean }>("/public/auth/login", payload);
}

export async function registerCustomer(payload: {
  name: string;
  email: string;
  phone: string;
  password: string;
  password_confirmation: string;
  type: string;
  gender: string;
  date_of_birth: string;
}) {
  return post<{ success: boolean }>("/public/auth/register", payload);
}

export async function logoutCustomer() {
  return post<{ success: boolean }>("/public/auth/logout");
}

export async function resendCustomerVerification(payload: { email: string }) {
  return post<{ success: boolean; message?: string }>("/public/shop/auth/email/resend-verification", payload);
}

export async function verifyCustomerEmail(payload: {
  id: string;
  hash: string;
  expires?: string | null;
  signature?: string | null;
}) {
  const query = new URLSearchParams();
  if (payload.expires) query.set("expires", payload.expires);
  if (payload.signature) query.set("signature", payload.signature);

  const queryString = query.toString();
  const url = `/public/shop/auth/email/verify/${payload.id}/${payload.hash}${queryString ? `?${queryString}` : ""}`;

  return get<{ success: boolean; message?: string }>(url);
}

export async function forgotCustomerPassword(payload: { email: string }) {
  return post<{ success: boolean; message?: string }>("/public/shop/auth/password/forgot", payload);
}

export async function resetCustomerPassword(payload: {
  email: string;
  token: string;
  password: string;
  password_confirmation: string;
}) {
  return post<{ success: boolean; message?: string }>("/public/shop/auth/password/reset", payload);
}

export async function getCart(): Promise<CartResponse> {
  const response = await get<{ data: CartResponse }>("/public/shop/cart", {
    includeSessionToken: true,
    headers: { Accept: "application/json" },
  });
  return response.data;
}

export async function addOrUpdateCartItem(payload: {
  product_id: number;
  product_variant_id?: number;
  quantity: number;
}): Promise<CartResponse> {
  const response = await post<{ data: CartResponse }>(
    "/public/shop/cart/items",
    payload,
    { includeSessionToken: true, headers: { Accept: "application/json" } },
  );

  return response.data;
}

export async function addCartItemIncrement(payload: {
  product_id: number;
  product_variant_id?: number;
  quantity: number;
}): Promise<CartResponse> {
  const response = await post<{ data: CartResponse }>(
    "/public/shop/cart/items/add",
    payload,
    { includeSessionToken: true, headers: { Accept: "application/json" } },
  );

  return response.data;
}

export async function updateCartItem(
  itemId: number,
  payload: {
    product_variant_id?: number;
    quantity?: number;
  },
): Promise<CartResponse> {
  const response = await patch<{ data: CartResponse }>(
    `/public/shop/cart/items/${itemId}`,
    payload,
    { includeSessionToken: true, headers: { Accept: "application/json" } },
  );

  return response.data;
}

export async function removeCartItem(itemId: number): Promise<CartResponse> {
  const response = await del<{ data: CartResponse }>(
    `/public/shop/cart/items/${itemId}`,
    { includeSessionToken: true, headers: { Accept: "application/json" } },
  );

  return response.data;
}

export async function resetCartSession(): Promise<CartResponse> {
  const response = await post<{ data: CartResponse }>(
    "/public/shop/cart/reset",
    undefined,
    { includeSessionToken: true, headers: { Accept: "application/json" } },
  );

  return response.data;
}

export async function mergeCart(payload?: { session_token?: string }) {
  return post<{ success: boolean }>("/public/shop/cart/merge", payload, { includeSessionToken: payload?.session_token === undefined });
}

export type CheckoutPreviewPayload = {
  items?: {
    product_id: number;
    product_variant_id?: number | null;
    quantity: number;
    is_reward?: boolean;
    reward_redemption_id?: number | null;
  }[];
  voucher_code?: string | null;
  customer_voucher_id?: number | null;
  shipping_method: "shipping" | "self_pickup";
  store_location_id?: number | null;
  shipping_postcode?: string | null;
  shipping_country?: string | null;
  shipping_state?: string | null;
  billing_same_as_shipping?: boolean;
  billing_name?: string;
  billing_phone?: string;
  billing_address_line1?: string;
  billing_address_line2?: string | null;
  billing_city?: string;
  billing_state?: string;
  billing_postcode?: string;
  billing_country?: string;
  session_token?: string | null;
};

export type CheckoutPayload = {
  items?: Array<{
    product_id: number;
    product_variant_id?: number | null;
    quantity: number;
    is_reward?: boolean;
    reward_redemption_id?: number;
  }>;
  session_token?: string | null;
  payment_method: string;
  shipping_method: "shipping" | "self_pickup";
  shipping_name?: string;
  shipping_phone?: string;
  shipping_address_line1?: string;
  shipping_address_line2?: string | null;
  shipping_city?: string;
  shipping_state?: string;
  shipping_country?: string;
  shipping_postcode?: string;
  billing_same_as_shipping?: boolean;
  billing_name?: string;
  billing_phone?: string;
  billing_address_line1?: string;
  billing_address_line2?: string | null;
  billing_city?: string;
  billing_state?: string;
  billing_country?: string;
  billing_postcode?: string;
  store_location_id?: number | null;
  bank_account_id?: number | null;
  billplz_gateway_option_id?: number | null;
  voucher_code?: string | null;
  customer_voucher_id?: number | null;
};

export type CreateOrderResponse = {
  order_id: number;
  order_no: string;
  grand_total: string;
  payment_status: string;
  status: string;
  payment_method: string;
  payment_provider?: string | null;
  payment_reference?: string | null;
  payment_url?: string | null;
  payment: {
    provider: "billplz" | "manual";
    billplz_id?: string | null;
    billplz_url?: string | null;
  };
  bank_account?: PublicBankAccount | null;
};

export type PublicStoreLocation = {
  id: number;
  name: string;
  code?: string | null;
  display_code?: string | null;
  address_line1: string;
  address_line2?: string | null;
  city: string;
  state: string | null;
  postcode: string | null;
  country: string;
  phone: string | null;
  opening_hours?: Record<string, string> | null;
  images?: StoreLocationImage[];
};

export type PickupStoreLocation = PublicStoreLocation & {
  eligible: boolean;
  ineligibility_reason: string | null;
};

export type OrderLookupItemSummary = {
  name: string;
  variant_name?: string | null;
  quantity: number;
  unit_price?: number | null;
  line_total?: number | null;
  image_url?: string | null;
};

export type OrderLookupResponse = {
  order_id: number;
  order_no: string;
  grand_total: number | string;
  payment_method: string;
  payment_provider?: string | null;
  payment_reference?: string | null;
  payment_url?: string | null;
  payment_status: string;
  status: string;
  contact_name?: string | null;
  contact_phone?: string | null;
  contact_email?: string | null;
  items?: OrderLookupItemSummary[];
  bank_account?: PublicBankAccount | null;
  pickup_store?: PublicStoreLocation | null;
  uploads: { id: number; file_url: string | null; status?: string; note?: string | null; created_at: string }[];
};

export type OrderTrackingResponse = {
  data: {
    order_no: string;
    status: string;
    tracking_no: string | null;
    courier: string | null;
    shipped_at?: string | null;
    shipping_method: string;
    totals: {
      subtotal: number | string;
      discount_total: number | string;
      shipping_fee: number | string;
      grand_total: number | string;
    };
    items: {
      product_id?: number | null;
      product_variant_id?: number | null;
      product_type?: string | null;
      is_variant_product?: boolean | null;
      product_name: string;
      product_slug?: string | null;
      variant_name?: string | null;
      variant_sku?: string | null;
      product_image?: string | null;
      cover_image_url?: string | null;
      quantity: number;
      unit_price: number | string;
      line_total: number | string;
    }[];
    returns?: {
      id: number;
      request_type: string | null;
      status: string;
      reason: string | null;
      created_at: string | null;
      items_count: number | null;
      items_quantity: number | null;
      return_courier_name: string | null;
      return_tracking_no: string | null;
      return_shipped_at: string | null;
      refund_amount: number | string | null;
      refund_method: string | null;
      refunded_at: string | null;
    }[];
  } | null;
  success: boolean;
  message?: string | null;
};

export async function previewCheckout(
  payload: CheckoutPreviewPayload,
): Promise<CheckoutPreviewResponse> {
  const response = await post<{ data: CheckoutPreviewResponse }>(
    "/public/shop/checkout/preview",
    payload,
    { includeSessionToken: payload.session_token === undefined, headers: { Accept: "application/json" } },
  );

  return response.data;
}

export async function createOrder(payload: CheckoutPayload): Promise<CreateOrderResponse> {
  const response = await post<{ data: CreateOrderResponse }>(
    "/public/shop/orders",
    payload,
    { includeSessionToken: payload.session_token === undefined, headers: { Accept: "application/json" } },
  );

  return response.data;
}

export type CancelOrderResponse = {
  order: {
    id: number;
    status: string;
    payment_status: string;
    reserve_expires_at?: string | null;
  };
};

export async function cancelOrder(orderId: number): Promise<CancelOrderResponse> {
  const response = await post<{ data: CancelOrderResponse }>(
    `/public/shop/orders/${orderId}/cancel`,
    undefined,
    { headers: { Accept: "application/json" } },
  );

  return response.data;
}

export type OrderPaymentResponse = {
  redirect_url: string;
};

export async function payOrder(orderId: number): Promise<OrderPaymentResponse> {
  const response = await post<{ data: OrderPaymentResponse }>(
    `/public/shop/orders/${orderId}/pay`,
    undefined,
    { headers: { Accept: "application/json" } },
  );

  return response.data;
}

export type CompleteOrderResponse = {
  order: {
    id: number;
    status: string;
    payment_status: string;
    completed_at?: string | null;
  };
};

export async function completeOrder(orderId: number): Promise<CompleteOrderResponse> {
  const response = await post<{ data: CompleteOrderResponse }>(
    `/public/shop/orders/${orderId}/complete`,
    undefined,
    { headers: { Accept: "application/json" } },
  );

  return response.data;
}

export async function getBankAccounts(): Promise<PublicBankAccount[]> {
  const response = await get<{ data: PublicBankAccount[] }>("/public/shop/bank-accounts?type=ecommerce", {
    headers: { Accept: "application/json" },
  });

  return response.data;
}

export async function getPaymentGateways(): Promise<PublicPaymentGateway[]> {
  // NEW ENHANCEMENT — ecommerce-shop-query-v1: slim endpoint (was full homepage)
  const response = await get<{ data?: { payment_gateways?: PublicPaymentGateway[] } }>(
    "/public/shop/payment-gateways?type=ecommerce",
    { includeSessionToken: true, headers: { Accept: "application/json" } },
  );

  return (response.data?.payment_gateways ?? []).filter((gateway) => gateway.is_active !== false && gateway.allow_checkout !== false);
}

export async function getBillplzPaymentGatewayOptions(params: {
  type: "ecommerce" | "booking";
  gateway_group: "online_banking" | "credit_card";
}): Promise<BillplzPaymentGatewayOption[]> {
  const search = new URLSearchParams({
    type: params.type,
    gateway_group: params.gateway_group,
  });
  const response = await get<{ data?: BillplzPaymentGatewayOption[] }>(`/payment-gateway-options?${search.toString()}`, {
    headers: { Accept: "application/json" },
  });
  return response.data ?? [];
}

export async function getStoreLocations(feature?: "reviews"): Promise<PublicStoreLocation[]> {
  const suffix = feature ? `?for=${feature}` : "";
  const response = await get<{ data: PublicStoreLocation[] }>(`/public/shop/store-locations${suffix}`, {
    headers: { Accept: "application/json" },
  });

  return response.data;
}

export async function getPickupStoreLocations(
  payload: Pick<CheckoutPayload, "items" | "session_token">,
): Promise<PickupStoreLocation[]> {
  const response = await post<{ data: PickupStoreLocation[] }>(
    "/public/shop/checkout/pickup-locations",
    payload,
    { includeSessionToken: payload.session_token === undefined, headers: { Accept: "application/json" } },
  );

  return response.data;
}

export async function getStoreLocationDetail(id: number, feature?: "reviews"): Promise<PublicStoreLocation> {
  const suffix = feature ? `?for=${feature}` : "";
  const response = await get<{ data: PublicStoreLocation }>(`/public/shop/store-locations/${id}${suffix}`, {
    headers: { Accept: "application/json" },
  });

  return response.data;
}

export async function getCustomerVouchers(params?: { status?: string }): Promise<CustomerVoucher[]>{

// export async function getCustomerVouchers(params?: {
//   status?: string;
//   is_reward_only?: boolean;
// }): Promise<CustomerVoucher[]> {
  const search = new URLSearchParams();
  if (params?.status) {
    search.set("status", params.status);
  }
  // if (params?.is_reward_only !== undefined) {
  //   search.set("is_reward_only", String(params.is_reward_only));
  // }

  const response = await get<{ data: CustomerVoucher[] }>(
    `/public/shop/vouchers${search.toString() ? `?${search.toString()}` : ""}`,
    { headers: { Accept: "application/json" } },
  );

  return response.data ?? [];
}

export async function getPublicVoucherDetail(voucherId: number): Promise<PublicVoucherDetail> {
  const response = await get<{ data: PublicVoucherDetail }>(
    `/public/shop/vouchers/${voucherId}`,
    { headers: { Accept: "application/json" } },
  );

  return response.data;
}

export async function getPageReviewSettings(): Promise<PageReviewSetting> {
  const response = await get<{ data: PageReviewSetting }>("/public/shop/reviews/settings", {
    headers: { Accept: "application/json" },
  });

  return response.data;
}

export async function getPageReviews(params: {
  store_location_id: number;
  page?: number;
  per_page?: number;
}): Promise<PageReviewList> {
  const search = new URLSearchParams({ store_location_id: String(params.store_location_id) });

  if (params.page) {
    search.set("page", String(params.page));
  }

  if (params.per_page) {
    search.set("per_page", String(params.per_page));
  }

  const response = await get<{ data: PageReviewList }>(`/public/shop/reviews?${search.toString()}`, {
    headers: { Accept: "application/json" },
  });

  return response.data;
}

export type SubmitPageReviewPayload = {
  store_location_id: number;
  name?: string;
  email?: string | null;
  rating: number;
  title?: string | null;
  body?: string;
  content?: string;
  photos?: File[] | null;
};

export async function submitPageReview(payload: SubmitPageReviewPayload): Promise<PageReview> {
  const formData = new FormData();
  formData.append("store_location_id", String(payload.store_location_id));
  formData.append("rating", String(payload.rating));

  if (payload.title !== undefined && payload.title !== null) {
    formData.append("title", payload.title);
  }

  if (payload.content ?? payload.body) {
    formData.append("content", payload.content ?? payload.body ?? "");
  }

  if (payload.name) {
    formData.append("name", payload.name);
  }

  if (payload.email) {
    formData.append("email", payload.email);
  }

  if (payload.photos) {
    payload.photos.forEach((file) => formData.append("photos[]", file));
  }

  const response = await post<{ data: PageReview }>("/public/shop/reviews", undefined, {
    body: formData,
    headers: { Accept: "application/json" },
  });

  return response.data;
}

export async function lookupOrder(orderNo?: string | null, orderId?: number | null): Promise<OrderLookupResponse> {
  const search = new URLSearchParams();
  if (orderNo) {
    search.set("order_no", orderNo);
  }
  if (orderId) {
    search.set("order_id", String(orderId));
  }
  if (!search.has("order_no") && !search.has("order_id")) {
    throw new Error("Missing order reference.");
  }

  const response = await get<{ data: OrderLookupResponse }>(`/public/shop/orders/lookup?${search.toString()}`, {
    headers: { Accept: "application/json" },
  });

  return response.data;
}

export async function trackGuestOrder(payload: {
  order_no: string;
  email?: string;
  phone?: string;
}): Promise<OrderTrackingResponse> {
  const res = await fetch("/api/proxy/public/shop/orders/track", {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json",
    },
    body: JSON.stringify(payload),
  });

  let json: OrderTrackingResponse;
  try {
    json = (await res.json()) as OrderTrackingResponse;
  } catch (error) {
    console.error("[trackGuestOrder] Failed to parse response", error);
    throw new Error("Unable to track order at this time.");
  }

  if (!res.ok) {
    return {
      data: null,
      success: false,
      message: json?.message ?? "Order not found or verification failed.",
    };
  }

  return json;
}

export async function uploadPaymentSlip(orderId: number, slip: File, note?: string) {
  const formData = new FormData();
  formData.append("slip", slip);

  if (note) {
    formData.append("note", note);
  }

  return post<{ success: boolean }>(
    `/public/shop/orders/${orderId}/upload-slip`,
    undefined,
    { body: formData, includeSessionToken: true, headers: { Accept: "application/json" } },
  );
}

export async function getLoyaltyRewards() {
  const response = await get<{ data?: LoyaltyReward[]; meta?: unknown }>(
    "/public/shop/loyalty/rewards",
    { headers: { Accept: "application/json" } },
  );

  const payload = (response as { data?: LoyaltyReward[] })?.data ?? response;
  return (Array.isArray(payload) ? payload : []) as LoyaltyReward[];
}

export async function getMembershipTiers() {
  const response = await get<{ data?: LoyaltyTier[]; meta?: unknown }>(
    "/public/shop/membership/tiers",
    { headers: { Accept: "application/json" } },
  );

  const payload = (response as { data?: LoyaltyTier[] })?.data ?? response;
  return (Array.isArray(payload) ? payload : []) as LoyaltyTier[];
}

export async function redeemLoyaltyReward(rewardId: number) {
  return post<{ data?: unknown; message?: string }>(
    "/public/shop/loyalty/redeem",
    { reward_id: rewardId },
    { headers: { Accept: "application/json" } },
  );
}

export type Promotion = {
  id: number;
  name?: string | null;
  title?: string | null;
  is_active: boolean;
  trigger_type: 'quantity' | 'amount';
  promotion_products?: Array<{ product_id: number; product?: { id: number; name: string } }>;
  promotion_tiers?: Array<{
    min_qty?: number | null;
    min_amount?: number | null;
    discount_type: 'bundle_fixed_price' | 'percentage_discount' | 'fixed_discount';
    discount_value: number;
  }>;
};

export async function getPromotions(): Promise<Promotion[]> {
  try {
    const response = await get<{ data: Promotion[] } | Promotion[]>("/public/shop/promotions?active_only=true&current_only=true", {
      headers: { Accept: "application/json" },
    });

    // Handle different response formats
    if (Array.isArray(response)) {
      return response;
    }
    if (response && typeof response === 'object' && 'data' in response) {
      return Array.isArray(response.data) ? response.data : [];
    }
    return [];
  } catch (error) {
    console.error('Failed to fetch promotions:', error);
    return [];
  }
}

export async function getLoyaltyHistory(options?: { page?: number; perPage?: number }) {
  const params = new URLSearchParams();
  if (options?.page) {
    params.set("page", options.page.toString());
  }
  if (options?.perPage) {
    params.set("per_page", options.perPage.toString());
  }

  const query = params.toString();
  const response = await get<{
    data?: {
      data?: LoyaltyHistoryEntry[];
      current_page?: number;
      last_page?: number;
      per_page?: number;
      total?: number;
      meta?: unknown;
      [key: string]: unknown;
    } | LoyaltyHistoryEntry[];
    meta?: unknown;
  }>(
    `/public/shop/loyalty/history${query ? `?${query}` : ""}`,
    { headers: { Accept: "application/json" } },
  );

  const payload = response?.data ?? response;
  const items: LoyaltyHistoryEntry[] = Array.isArray(payload)
    ? payload
    : Array.isArray(payload?.data)
      ? payload.data
      : Array.isArray((payload as { items?: LoyaltyHistoryEntry[] })?.items)
        ? ((payload as { items?: LoyaltyHistoryEntry[] }).items ?? [])
        : [];

  const metaPayload =
    (payload && typeof payload === "object"
      ? (payload as {
          current_page?: number;
          last_page?: number;
          per_page?: number;
          total?: number;
          meta?: { current_page?: number; last_page?: number; per_page?: number; total?: number };
        })
      : {}) ?? {};

  const metaFromNested = metaPayload.meta ?? {};

  const pagination = {
    current_page: Number(metaPayload.current_page ?? (metaFromNested as { current_page?: number }).current_page ?? 1),
    last_page: Number(metaPayload.last_page ?? (metaFromNested as { last_page?: number }).last_page ?? 1),
    per_page: Number(metaPayload.per_page ?? (metaFromNested as { per_page?: number }).per_page ?? items.length),
    total: Number(metaPayload.total ?? (metaFromNested as { total?: number }).total ?? items.length),
  };

  const normalizedItems = items.map((item) => ({
    ...item,
    type: item.type,
    points_change: Number(item.points_change),
  })) as LoyaltyHistoryEntry[];

  return {
    items: normalizedItems,
    pagination,
  } as LoyaltyHistoryResponse;
}

export async function getAccountOverview() {
  const response = await get<{ data: AccountOverview }>("/public/shop/account/overview", {
    headers: { Accept: "application/json" },
  });

  return response.data;
}

export async function toggleWishlist(productId: number) {
  const response = await post<{ data: { is_favorited: boolean; product_id: number; session_token?: string } }>(
    "/public/shop/wishlist/toggle",
    { product_id: productId },
    { includeSessionToken: true, headers: { Accept: "application/json" } },
  );

  const data = response.data;

  if (data.session_token) {
    setSessionToken(data.session_token);
  }

  if (typeof window !== "undefined") {
    window.dispatchEvent(new CustomEvent("wishlist:updated", { detail: data }));
  }

  return data;
}

export async function getWishlistItems() {
  const response = await get<{
    data:
      | { items: WishlistItem[]; customer_id?: number | null; session_token?: string | null }
      | WishlistItem[];
  }>("/public/shop/wishlist", { includeSessionToken: true, headers: { Accept: "application/json" } });

  const payload = response.data;
  const items = Array.isArray(payload) ? payload : payload?.items ?? [];
  const sessionToken = Array.isArray(payload) ? null : payload?.session_token ?? null;
  const customerId = Array.isArray(payload) ? null : payload?.customer_id ?? null;

  if (sessionToken) {
    setSessionToken(sessionToken);
  }

  return { items, session_token: sessionToken, customer_id: customerId };
}

export async function mergeWishlist(payload?: { session_token?: string }) {
  return post<{ success?: boolean }>(
    "/public/shop/wishlist/merge",
    payload,
    { includeSessionToken: payload?.session_token === undefined },
  );
}

export type CustomerWalletTransaction = {
  id: number;
  transaction_no: string;
  type: string;
  direction: "credit" | "debit" | string;
  amount: string;
  balance_before: string;
  balance_after: string;
  workspace_type?: string | null;
  payment_gateway_key?: string | null;
  payment_method_label?: string | null;
  reference_no?: string | null;
  source_id?: string | null;
  status: string;
  remark?: string | null;
  created_at: string;
  completed_at?: string | null;
  reserve_expires_at?: string | null;
  is_reserve_expired?: boolean;
  metadata?: Record<string, unknown> | null;
};

export type CustomerWallet = { balance: string; wallet_balance: string; customer_id: number };

export async function getCustomerWallet(): Promise<CustomerWallet> {
  const response = await get<{ data?: CustomerWallet }>("/public/shop/customer/wallet");
  return response.data ?? { balance: "0.00", wallet_balance: "0.00", customer_id: 0 };
}

export async function getCustomerWalletTransactions(options: {
  status?: string;
  page?: number;
  perPage?: number;
} = {}) {
  const status = options.status ?? "all";
  const page = options.page ?? 1;
  const perPage = options.perPage ?? 10;
  const response = await get<{
    data?: {
      transactions?: {
        data?: CustomerWalletTransaction[];
        current_page?: number;
        last_page?: number;
        per_page?: number;
        total?: number;
      } | CustomerWalletTransaction[];
    };
  }>(
    `/public/shop/customer/wallet/transactions?status=${encodeURIComponent(status)}&page=${page}&per_page=${perPage}`,
  );
  const tx = response.data?.transactions;
  if (Array.isArray(tx)) {
    return {
      transactions: tx,
      pagination: {
        current_page: 1,
        last_page: 1,
        per_page: tx.length,
        total: tx.length,
      },
    };
  }

  return {
    transactions: tx?.data ?? [],
    pagination: {
      current_page: Number(tx?.current_page ?? 1),
      last_page: Math.max(1, Number(tx?.last_page ?? 1)),
      per_page: Number(tx?.per_page ?? perPage),
      total: Number(tx?.total ?? 0),
    },
  };
}

export type CustomerWalletGateway = { key: string; name: string; config?: unknown; requires_proof?: boolean; gateway_key?: string; provider?: string };
export type CustomerWalletBankAccount = { id: number; label?: string | null; bank_name: string; account_name: string; account_no?: string; account_number?: string; qr_image_url?: string | null; instructions?: string | null; is_default?: boolean };

export async function getCustomerWalletPaymentGateways(workspaceType: string = "ecommerce") {
  const response = await get<{ data?: { payment_gateways?: CustomerWalletGateway[]; bank_accounts?: CustomerWalletBankAccount[] } }>(`/public/shop/customer/wallet/payment-gateways?workspace_type=${encodeURIComponent(workspaceType)}`);
  return { payment_gateways: response.data?.payment_gateways ?? [], bank_accounts: response.data?.bank_accounts ?? [] };
}

export async function createCustomerWalletTopup(payload: {
  amount: number | string;
  payment_gateway_key: string;
  payment_method_label?: string;
  workspace_type?: string;
  bank_account_id?: number;
  billplz_gateway_option_id?: number;
}) {
  return post<{
    success?: boolean;
    message?: string;
    data?: {
      topup?: CustomerWalletTransaction;
      payment_url?: string | null;
      requires_proof?: boolean;
    };
  }>("/public/shop/customer/wallet/topups", {
    ...payload,
    workspace_type: payload.workspace_type ?? "ecommerce",
  });
}

export async function uploadCustomerWalletPaymentProof(topupId: number, file: File) {
  const formData = new FormData();
  formData.append("payment_proof", file);
  return apiRequest<{ success?: boolean; message?: string; data?: { topup?: CustomerWalletTransaction } }>(`/public/shop/customer/wallet/topups/${topupId}/payment-proof`, "POST", {
    body: formData,
  });
}

export async function payCustomerWalletTopup(topupId: number) {
  return post<{
    success?: boolean;
    message?: string;
    data?: {
      topup?: CustomerWalletTransaction;
      payment_url?: string | null;
    };
  }>(`/public/shop/customer/wallet/topups/${topupId}/pay`, {});
}

export async function cancelCustomerWalletTopup(topupId: number) {
  return post<{
    success?: boolean;
    message?: string;
    data?: { topup?: CustomerWalletTransaction };
  }>(`/public/shop/customer/wallet/topups/${topupId}/cancel`, {});
}
