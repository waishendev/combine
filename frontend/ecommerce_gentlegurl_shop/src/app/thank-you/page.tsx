import PaymentResultClient from "@/components/thank-you/PaymentResultClient";

type ThankYouPageProps = {
  searchParams: Promise<{
    order_no?: string;
    order_id?: string;
    payment_method?: string;
  }>;
};

export default async function ThankYouPage({ searchParams }: ThankYouPageProps) {
  const params = await searchParams;
  const { order_no, payment_method, order_id } = params;
  const parsedOrderId = order_id ? Number(order_id) : null;

  return (
    <PaymentResultClient
      orderNo={order_no ?? null}
      orderId={Number.isNaN(parsedOrderId) ? null : parsedOrderId}
      paymentMethod={payment_method ?? null}
    />
  );
}
