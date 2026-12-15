"use client";

import { createContext, ReactNode, useCallback, useContext, useMemo, useState } from "react";
import { getMe, loginCustomer, logoutCustomer, registerCustomer } from "@/lib/apiClient";
import { AuthUser } from "@/lib/types";

type RegisterPayload = {
  name: string;
  email: string;
  phone: string;
  password: string;
  password_confirmation: string;
  type: string;
  gender: string;
  date_of_birth: string;
};

type AuthContextValue = {
  user: AuthUser | null;
  loading: boolean;
  login: (email: string, password: string) => Promise<void>;
  register: (payload: RegisterPayload) => Promise<void>;
  logout: () => Promise<void>;
  refresh: () => Promise<void>;
};

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({
  children,
  initialUser = null,
}: {
  children: ReactNode;
  initialUser?: AuthUser | null;
}) {
  const [user, setUser] = useState<AuthUser | null>(initialUser ?? null);
  const [loading, setLoading] = useState(false);

  const refresh = useCallback(async () => {
    try {
      setLoading(true);
      const me = await getMe();
      setUser(me ?? null);
    } catch {
      setUser(null);
    } finally {
      setLoading(false);
    }
  }, []);

  const login = useCallback(async (email: string, password: string) => {
    setLoading(true);
    try {
      await loginCustomer({ email, password });
      await refresh();
    } finally {
      setLoading(false);
    }
  }, [refresh]);

  const register = useCallback(async (payload: RegisterPayload) => {
    setLoading(true);
    try {
      await registerCustomer(payload);
    } finally {
      setLoading(false);
    }
  }, []);

  const logout = useCallback(async () => {
    setLoading(true);
    try {
      await logoutCustomer();
    } catch {
      // Clear local auth even if the API call fails (e.g. 419/401).
    } finally {
      setUser(null);
      setLoading(false);
    }
  }, []);

  const value = useMemo(() => ({ user, loading, login, register, logout, refresh }), [user, loading, login, register, logout, refresh]);

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth() {
  const value = useContext(AuthContext);
  if (!value) throw new Error("useAuth must be used inside AuthProvider");
  return value;
}
