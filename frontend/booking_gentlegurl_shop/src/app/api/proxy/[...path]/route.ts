import { NextRequest, NextResponse } from "next/server";

export async function GET(
  request: NextRequest,
  { params }: { params: Promise<{ path: string[] }> },
) {
  const resolvedParams = await params;
  return handleRequest(request, resolvedParams, "GET");
}

export async function POST(
  request: NextRequest,
  { params }: { params: Promise<{ path: string[] }> },
) {
  const resolvedParams = await params;
  return handleRequest(request, resolvedParams, "POST");
}

export async function PUT(
  request: NextRequest,
  { params }: { params: Promise<{ path: string[] }> },
) {
  const resolvedParams = await params;
  return handleRequest(request, resolvedParams, "PUT");
}

export async function DELETE(
  request: NextRequest,
  { params }: { params: Promise<{ path: string[] }> },
) {
  const resolvedParams = await params;
  return handleRequest(request, resolvedParams, "DELETE");
}

export async function PATCH(
  request: NextRequest,
  { params }: { params: Promise<{ path: string[] }> },
) {
  const resolvedParams = await params;
  return handleRequest(request, resolvedParams, "PATCH");
}

async function handleRequest(
  request: NextRequest,
  { path }: { path: string[] },
  method: string,
) {
  try {
    const baseUrl = process.env.NEXT_PUBLIC_API_BASE_URL || "http://127.0.0.1:8000";

    // 👇 IMPORTANT: MUST be exactly /api/${path.join('/')}
    // so /api/proxy/public/auth/register -> /api/public/auth/register
    const apiPath = `/api/${path.join("/")}`;
    const url = `${baseUrl}${apiPath}`;

    const searchParams = request.nextUrl.searchParams.toString();
    const fullUrl = searchParams ? `${url}?${searchParams}` : url;

    // console.log("[Shop Proxy] Forwarding:", method, fullUrl);
    //console.log("[Shop Proxy DEBUG]", method, apiPath, "=>", fullUrl);

    // Forward cookies
    const allCookies = request.cookies.getAll();
    const cookieHeader =
      allCookies.map((c) => `${c.name}=${c.value}`).join("; ") ||
      request.headers.get("cookie") ||
      "";

    let body: BodyInit | undefined;
    let contentType = request.headers.get("content-type") || "";
    const isFormData = contentType.includes("multipart/form-data");

    if (["POST", "PUT", "PATCH"].includes(method)) {
      if (isFormData) {
        // Stream raw multipart through — re-parsing FormData doubles memory and can trip proxy limits.
        body = request.body ?? undefined;
      } else {
        try {
          const json = await request.json();
          body = JSON.stringify(json);
          contentType = "application/json";
        } catch {
          const text = await request.text().catch(() => "");
          body = text || undefined;
        }
      }
    }

    const fetchHeaders: HeadersInit = {
      Accept: "application/json",
    };

    if (isFormData && contentType) {
      // Must keep original boundary when streaming raw multipart.
      fetchHeaders["Content-Type"] = contentType;
    } else if (!isFormData && body) {
      fetchHeaders["Content-Type"] = contentType || "application/json";
    }

    if (cookieHeader) {
      fetchHeaders["Cookie"] = cookieHeader;
    }

    const sessionToken = request.headers.get("x-session-token");
    if (sessionToken) {
      fetchHeaders["X-Session-Token"] = sessionToken;
    }

    const bookingGuestToken = request.headers.get("x-booking-guest-token");
    if (bookingGuestToken) {
      fetchHeaders["X-Booking-Guest-Token"] = bookingGuestToken;
    }

    const authorization = request.headers.get("authorization");
    if (authorization) {
      fetchHeaders["Authorization"] = authorization;
    }

    const workspace = request.headers.get("x-workspace") || "booking";
    fetchHeaders["X-Workspace"] = workspace;

    const backendResponse = await fetch(fullUrl, {
      method,
      headers: fetchHeaders,
      ...(body && { body }),
      // Required by Node when forwarding a request body stream.
      ...(isFormData && body ? ({ duplex: "half" } as RequestInit) : {}),
    });

    const responseContentType = backendResponse.headers.get("content-type") || "";

    if (responseContentType.includes("application/pdf")) {
      const pdfBuffer = await backendResponse.arrayBuffer();
      const headers = new Headers();
      headers.set("Content-Type", responseContentType);

      const contentDisposition = backendResponse.headers.get("content-disposition");
      if (contentDisposition) {
        headers.set("Content-Disposition", contentDisposition);
      }

      return new NextResponse(pdfBuffer, {
        status: backendResponse.status,
        headers,
      });
    }

    const responseText = await backendResponse.text();

    if (
      responseContentType.includes("application/json") ||
      responseText.trim().startsWith("{") ||
      responseText.trim().startsWith("[")
    ) {
      let data: unknown = {};
      if (responseText.trim() !== "") {
        try {
          data = JSON.parse(responseText);
        } catch {
          return NextResponse.json(
            {
              success: false,
              message: `Upstream returned invalid JSON (HTTP ${backendResponse.status}).`,
            },
            { status: backendResponse.status || 502 },
          );
        }
      }

      const nextResponse = NextResponse.json(data, {
        status: backendResponse.status,
      });

      // Handle set-cookie headers - use getAll() to get all set-cookie headers
      const setCookieHeaders = backendResponse.headers.getSetCookie?.() || [];
      
      // Fallback: if getAll() is not available, try get() and parse manually
      if (setCookieHeaders.length === 0) {
        const setCookieHeader = backendResponse.headers.get("set-cookie");
        if (setCookieHeader) {
          // Parse comma-separated cookies (but be careful with dates that contain commas)
          // Simple approach: split by ", " but this might break with complex cookies
          const cookieStrings = setCookieHeader.split(/,\s*(?=\w+\=)/);
          cookieStrings.forEach((cookieString) => {
            const parts = cookieString.split(";");
            const [nameValue] = parts;
            const [name, ...valueParts] = nameValue.split("=");
            const value = valueParts.join("=");

            if (!name || !value) return;

            let httpOnly = false;
            let sameSite: "strict" | "lax" | "none" = "lax";
            let path = "/";
            let maxAge: number | undefined;
            let secure = false;
            let expires: Date | undefined;

            parts.slice(1).forEach((attr) => {
              const trimmed = attr.trim().toLowerCase();
              if (trimmed === "httponly") httpOnly = true;
              if (trimmed === "secure") secure = true;
              if (trimmed.startsWith("samesite=")) {
                const samesiteValue = trimmed.split("=")[1];
                if (samesiteValue === "strict" || samesiteValue === "none") {
                  sameSite = samesiteValue;
                }
              }
              if (trimmed.startsWith("path=")) {
                path = trimmed.split("=")[1];
              }
              if (trimmed.startsWith("max-age=")) {
                maxAge = parseInt(trimmed.split("=")[1], 10);
              }
              if (trimmed.startsWith("expires=")) {
                const expiresValue = attr.trim().substring(8);
                expires = new Date(expiresValue);
              }
            });

            nextResponse.cookies.set(name.trim(), value.trim(), {
              httpOnly,
              sameSite,
              path,
              secure,
              ...(maxAge && { maxAge }),
              ...(expires && { expires }),
            });
          });
        }
      } else {
        // Use getAll() result - parse each cookie string
        setCookieHeaders.forEach((cookieString) => {
          const parts = cookieString.split(";");
          const [nameValue] = parts;
          const [name, ...valueParts] = nameValue.split("=");
          const value = valueParts.join("=");

          if (!name || !value) return;

          let httpOnly = false;
          let sameSite: "strict" | "lax" | "none" = "lax";
          let path = "/";
          let maxAge: number | undefined;
          let secure = false;
          let expires: Date | undefined;

          parts.slice(1).forEach((attr) => {
            const trimmed = attr.trim().toLowerCase();
            if (trimmed === "httponly") httpOnly = true;
            if (trimmed === "secure") secure = true;
            if (trimmed.startsWith("samesite=")) {
              const samesiteValue = trimmed.split("=")[1];
              if (samesiteValue === "strict" || samesiteValue === "none") {
                sameSite = samesiteValue;
              }
            }
            if (trimmed.startsWith("path=")) {
              path = trimmed.split("=")[1];
            }
            if (trimmed.startsWith("max-age=")) {
              maxAge = parseInt(trimmed.split("=")[1], 10);
            }
            if (trimmed.startsWith("expires=")) {
              const expiresValue = attr.trim().substring(8);
              expires = new Date(expiresValue);
            }
          });

          nextResponse.cookies.set(name.trim(), value.trim(), {
            httpOnly,
            sameSite,
            path,
            secure,
            ...(maxAge && { maxAge }),
            ...(expires && { expires }),
          });
        });
      }

      return nextResponse;
    }

    // non-JSON
    return NextResponse.json(
      {
        error: "Backend returned non-JSON response",
        status: backendResponse.status,
        contentType: responseContentType,
        rawResponse: responseText.substring(0, 500),
      },
      { status: backendResponse.status || 500 },
    );
  } catch (error) {
    console.error("[Shop Proxy] Error:", error);
    return NextResponse.json(
      {
        error: "Failed to connect to backend server",
        message: error instanceof Error ? error.message : "Unknown error",
      },
      { status: 500 },
    );
  }
}
