export type BookingServiceCategory = {
  id: number;
  name: string;
  cn_name?: string | null;
  slug: string;
  description?: string | null;
  image_path?: string | null;
  image_url?: string | null;
  is_active: boolean;
  sort_order: number;
  service_count: number;
};

export type PublicBookingStoreLocation = {
  id: number;
  name: string;
  code: string;
  address_line1?: string | null;
  address_line2?: string | null;
  city?: string | null;
  state?: string | null;
  postcode?: string | null;
  country?: string | null;
  phone?: string | null;
  opening_hours?: Record<string, unknown> | null;
  images?: Array<{ id: number; image_url?: string | null }>;
};

export type Service = {
  id: number;
  name: string;
  cn_name?: string | null;
  description?: string;
  service_type: "premium" | "standard";
  duration_minutes: number;
  deposit_amount: number;
  payment_status?: string;
  price: number;
  price_mode?: "fixed" | "range" | string;
  price_range_min?: number | null;
  price_range_max?: number | null;
  category?: string;
  sort_order?: number;
  image_path?: string | null;
  image_url?: string | null;
  primary_slots?: Array<{ id: number; start_time: string; sort_order: number; is_active: boolean }>;
  questions?: BookingServiceQuestion[];
  allow_photo_upload?: boolean;
};
export type BookingServiceQuestion = {
  id: number;
  title: string;
  cn_title?: string | null;
  description?: string | null;
  cn_description?: string | null;
  question_type: "single_choice" | "multi_choice";
  is_required: boolean;
  sort_order: number;
  options: BookingServiceQuestionOption[];
};

export type BookingServiceQuestionOption = {
  id: number;
  label: string;
  cn_label?: string | null;
  linked_booking_service_id?: number | null;
  linked_cn_name?: string | null;
  extra_duration_min: number;
  extra_price: number;
  /** When option is linked to a booking service that uses range pricing. */
  linked_price_mode?: "fixed" | "range" | string | null;
  linked_price_range_min?: number | null;
  linked_price_range_max?: number | null;
  sort_order: number;
  is_active: boolean;
  /** Present when the option is linked to another booking service (same as SERVICES list images). */
  image_path?: string | null;
  image_url?: string | null;
  linked_description?: string | null;
  linked_service_type?: "premium" | "standard" | null;
  /** Linked booking service deposit — used with tier rules (same as cart). */
  linked_deposit_amount?: number | null;
};

export type Staff = {
  id: number;
  name: string;
  avatar?: string | null;
  avatar_path?: string | null;
  avatar_url?: string | null;
  position?: string | null;
  description?: string | null;
  bio?: string;
};

export type BookingSlot = {
  start_at?: string;
  end_at?: string;
  start_time?: string;
  end_time?: string;
  is_available?: boolean;
  label?: string;
  slot_kind?: "primary" | "fallback" | "standard";
  configured_primary_time?: string | null;
  matched_primary_time?: string | null;
  is_primary?: boolean;
  is_fallback?: boolean;
  /** Set by GET /booking/availability/pooled — staff who can take this slot. */
  available_staff_ids?: number[];
};

export type BookingCartItemPhoto = {
  id: number;
  file_url: string;
  original_name?: string;
  mime_type?: string;
  size?: number;
};

export type BookingCartItem = {
  id: number;
  service_id: number;
  service_name: string;
  service_cn_name?: string | null;
  staff_id: number;
  staff_name: string;
  service_type: "premium" | "standard";
  price_mode?: "fixed" | "range" | string;
  price_range_min?: number | null;
  price_range_max?: number | null;
  start_at: string;
  end_at: string;
  addon_duration_min?: number;
  addon_price?: number;
  /** Main service menu price (before add-ons). */
  listed_service_price?: number;
  selected_options?: BookingServiceQuestionOption[];
  allow_photo_upload?: boolean;
  photos?: BookingCartItemPhoto[];
  expires_at: string;
  status: string;
  deposit_amount?: number | null;
  main_deposit_amount?: number | null;
  addon_deposit_amount?: number | null;
  addon_deposit_items?: Array<{
    id?: number | null;
    booking_service_id?: number | null;
    label: string;
    deposit_contribution: number;
    package_claim?: BookingCartPackageClaim | null;
  }>;
  package_claim_status?: "reserved" | "consumed" | "released" | null;
  package_claims?: BookingCartPackageClaim[];
  /** True when a package balance is reserved/consumed for the main service (add-ons billed separately). */
  package_covers_main_service?: boolean;
  /** Listed main-service deposit on the service (for “was RM X” copy when package covers main). */
  reference_main_deposit?: number;
  customer_remarks?: string | null;
};

export type BookingCartPackageClaim = {
  usage_id: number;
  customer_service_package_id: number;
  package_name: string;
  booking_service_id: number;
  status: "reserved" | "consumed" | "released" | string;
  used_qty: number;
};

export type BookingCart = {
  id: string | null;
  store_location_id?: number | null;
  store_location?: {
    id: number;
    name: string;
    code?: string | null;
  } | null;
  status: string;
  items: BookingCartItem[];
  package_items: BookingCartPackageItem[];
  deposit_total: number;
  main_deposit_total?: number;
  addon_deposit_total?: number;
  addon_total?: number;
  package_total: number;
  cart_total: number;
  next_expiry_at: string | null;
  allow_booking_without_deposit?: boolean;
};

export type BookingCartPackageItem = {
  id: number;
  service_package_id: number;
  package_name: string;
  qty: number;
  unit_price: number;
  line_total: number;
  status: string;
};

export type BookingProductSelectedOptionGroup = {
  question_id?: number;
  title?: string | null;
  cn_title?: string | null;
  options?: Array<{
    id?: number;
    label?: string | null;
    cn_label?: string | null;
    extra_price?: number | string | null;
  }>;
};

export type BookingRecord = {
  id: number;
  booking_code?: string | null;
  status: string;
  item_type?: string | null;
  service_name: string;
  service_cn_name?: string | null;
  service_blocks?: Array<{
    service_id?: number | null;
    name: string;
    cn_name?: string | null;
    amount?: number | null;
    price_mode?: string | null;
    price_range_min?: number | null;
    price_range_max?: number | null;
    price_finalized?: boolean | null;
    duration_min?: number | null;
    is_original?: boolean | null;
    add_ons?: Array<{
      id?: number | null;
      service_id?: number | null;
      name: string;
      cn_name?: string | null;
      extra_duration_min: number;
      extra_price: number;
      quantity?: number | null;
      line_gross_amount?: number | null;
      price_mode?: string | null;
      price_range_min?: number | null;
      price_range_max?: number | null;
      price_finalized?: boolean | null;
    }>;
  }>;
  add_ons?: Array<{
    id?: number | null;
    name: string;
    cn_name?: string | null;
    extra_duration_min: number;
    extra_price: number;
    quantity?: number | null;
    line_gross_amount?: number | null;
  }>;
  addon_total_duration_min?: number;
  addon_total_price?: number;
  service_total?: number | null;
  deposit_paid?: number | null;
  linked_booking_deposit_total?: number | null;
  deposit_previously_collected_amount?: number | null;
  settlement_paid?: number | null;
  package_offset?: number | null;
  balance_due?: number | null;
  amount_due_now?: number | null;
  total_paid?: number | null;
  has_pending_range_pricing?: boolean | null;
  estimated_duration_min?: number | null;
  staff_name?: string | null;
  store_location_id?: number | null;
  store_location?: {
    id: number;
    name: string;
    code?: string | null;
  } | null;
  starts_at: string;
  end_at?: string | null;
  ends_at?: string | null;
  deposit_amount: number;
  payment_status?: string;
  reschedule_count?: number;
  cancellation_request?: {
    id: number;
    status: 'pending' | 'approved' | 'rejected';
    requested_at?: string | null;
  } | null;
  package_claim_status?: 'reserved' | 'consumed' | 'released' | null;
  package_claims?: Array<{ usage_id: number; customer_service_package_id: number; package_name: string; booking_service_id: number; status: string; used_qty: number }>;
  latest_payment?: {
    id: number;
    status: string;
    provider: string;
    payment_method?: string | null;
    payment_url?: string | null;
    manual_status?: string | null;
    manual_slip_url?: string | null;
  } | null;
  paid_via_order?: {
    order_id: number;
    order_number: string;
    deposit_order_item_id: number;
    payment_method?: string | null;
    payment_status?: string | null;
    status?: string | null;
    payment_url?: string | null;
    payment_provider?: string | null;
    billplz_gateway_option_id?: number | null;
  } | null;
  receipts?: Array<{
    order_id: number;
    order_number: string;
    line_type: string;
    stage_label: string;
    amount: number;
    payment_method?: string | null;
    paid_at?: string | null;
    receipt_public_url?: string | null;
  }>;
  refunds?: Array<{
    id: number;
    refund_no: string;
    amount: number;
    method: string;
    method_label: string;
    reason?: string | null;
    is_void_refund?: boolean;
    channel?: string | null;
    processed_at?: string | null;
    created_at?: string | null;
    remark?: string | null;
    receipt_public_url?: string | null;
  }>;
  uploaded_item_photos?: BookingCartItemPhoto[];
  service_photos?: Array<{
    id: number;
    booking_id?: number | null;
    image_path?: string | null;
    image_url?: string | null;
    caption?: string | null;
    created_at?: string | null;
  }>;
  customer_remarks?: string | null;
  selected_booking_product_options?: BookingProductSelectedOptionGroup[];
  service?: {
    id: number;
    name: string;
    cn_name?: string | null;
    duration_min: number;
    deposit_amount: number;
    buffer_min: number;
    allow_photo_upload?: boolean;
  } | null;
};

export type AuthUser = {
  id: number;
  name: string;
  email: string;
  phone?: string;
  allow_booking_without_deposit?: boolean;
};

export type CustomerProfile = {
  id: number;
  name: string;
  email: string;
  phone: string;
  avatar: string | null;
  gender: string | null;
  date_of_birth: string | null;
  tier?: string;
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

export type UpdateCustomerProfilePayload = Partial<{
  name: string;
  phone: string | null;
  gender: string | null;
  date_of_birth: string | null;
  photo: File | null;
}>;


export type ServicePackage = {
  id: number;
  name: string;
  description?: string | null;
  selling_price: number;
  valid_days?: number | null;
  is_active?: boolean;
  items?: Array<{
    id: number;
    booking_service_id: number;
    quantity: number;
    booking_service?: { id: number; name: string };
  }>;
};

export type ServicePackageAvailability = {
  customer_service_package_id: number;
  service_package_id?: number;
  service_package_name?: string;
  booking_service_id: number;
  remaining_qty: number;
  expires_at?: string | null;
};


export type MyServicePackage = {
  id: number;
  status: string;
  started_at?: string | null;
  expires_at?: string | null;
  service_package?: ServicePackage;
  balances?: Array<{
    id: number;
    booking_service_id: number;
    total_qty: number;
    used_qty: number;
    remaining_qty: number;
    booking_service?: { id: number; name: string };
  }>;
};


export type BookingPolicy = {
  reschedule: {
    enabled: boolean;
    max_changes: number;
    cutoff_hours: number;
  };
  cancel: {
    customer_cancel_allowed: boolean;
    deposit_refundable: boolean;
  };
};

export type LandingHeading = {
  label: string;
  title: string;
  align: "left" | "center" | "right";
};

export type LandingGalleryItem = {
  src: string;
  caption: string;
  text?: string;
  text_align?: "left" | "center" | "right";
  link_url?: string;
};

export type LandingGallerySectionBlock = {
  is_active: boolean;
  heading: LandingHeading;
  items: LandingGalleryItem[];
};

export type LandingFaqItem = {
  question: string;
  answer: string;
};

export type LandingNailAcademyItem = {
  src: string;
  duration_badge: string;
  title: string;
  target_audience: string;
  curriculum: string[];
  details_link: string;
  details_label: string;
  text_align: "left" | "center" | "right";
};

export type LandingVisitStudioHoursRow = {
  day_range: string;
  time_range: string;
};

/** One physical branch/studio card inside Visit Our Studio. */
export type LandingVisitStudioLocation = {
  /** When false, location is hidden on the shop (kept in CRM). Defaults to true. */
  is_active?: boolean;
  /** Short branch label, e.g. George Town */
  tab_label: string;
  studio_name: string;
  address: string;
  google_maps_url: string;
  waze_url: string;
  whatsapp_phone: string;
  whatsapp_message: string;
  /** Legacy field — auto-migrated from whatsapp_url when present. */
  whatsapp_url?: string;
  google_maps_label: string;
  waze_label: string;
  whatsapp_label: string;
  opening_hours_heading: string;
  opening_hours: LandingVisitStudioHoursRow[];
  /** Two lines of small footer copy under opening hours (paste line break between lines). */
  bottom_label: string;
  column_order: "contact_left" | "hours_left";
};

export type LandingVisitStudio = {
  is_active: boolean;
  heading: LandingHeading;
  /** Preferred multi-branch shape. Legacy flat fields below are wrapped into locations[0] on read. */
  locations: LandingVisitStudioLocation[];
  /** @deprecated use locations[] */
  studio_name?: string;
  /** @deprecated use locations[] */
  address?: string;
  /** @deprecated use locations[] */
  google_maps_url?: string;
  /** @deprecated use locations[] */
  waze_url?: string;
  /** @deprecated use locations[] */
  whatsapp_phone?: string;
  /** @deprecated use locations[] */
  whatsapp_message?: string;
  /** @deprecated use locations[] */
  whatsapp_url?: string;
  /** @deprecated use locations[] */
  google_maps_label?: string;
  /** @deprecated use locations[] */
  waze_label?: string;
  /** @deprecated use locations[] */
  whatsapp_label?: string;
  /** @deprecated use locations[] */
  opening_hours_heading?: string;
  /** @deprecated use locations[] */
  opening_hours?: LandingVisitStudioHoursRow[];
  /** @deprecated use locations[] */
  bottom_label?: string;
  /** @deprecated use locations[] */
  column_order?: "contact_left" | "hours_left";
};

export type LandingSections = {
  hero: {
    is_active: boolean;
    label: string;
    title: string;
    subtitle: string;
    title_2?: string;
    subtitle_2?: string;
    cta_label: string;
    cta_link: string;
    /** When false, scribble layers under hero copy are hidden. Default true if omitted. */
    decorations_enabled?: boolean;
  };
  gallery: {
    is_active: boolean;
    heading: LandingHeading;
    items: LandingGalleryItem[];
  };
  service_menus?: LandingGallerySectionBlock[];
  our_artists_sections?: LandingGallerySectionBlock[];
  /** @deprecated use service_menus */
  service_menu?: LandingGallerySectionBlock;
  /** @deprecated use our_artists_sections */
  our_artists?: LandingGallerySectionBlock;
  nail_academy: {
    is_active: boolean;
    heading: LandingHeading;
    target_label: string;
    curriculum_label: string;
    items: LandingNailAcademyItem[];
  };
  faqs: {
    is_active: boolean;
    heading: LandingHeading;
    items: LandingFaqItem[];
  };
  notes: {
    is_active: boolean;
    heading: LandingHeading;
    items: string[];
  };
  visit_studio: LandingVisitStudio;
};

export type BookingLandingPage = {
  id: number | null;
  slug: string;
  /** Null when no active landing page exists (shop shows nothing until seeded or published). */
  sections: LandingSections | null;
};
