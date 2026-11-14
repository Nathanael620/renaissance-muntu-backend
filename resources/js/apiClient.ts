export type ApiError = {
    message: string;
    errors?: Record<string, string[]>;
};

const apiBaseUrl = (import.meta.env.VITE_API_URL ?? '/api').replace(/\/$/, '');

function getXsrfToken(): string | null {
    const cookie = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='));

    if (!cookie) {
        return null;
    }

    return decodeURIComponent(cookie.split('=').slice(1).join('='));
}

async function ensureCsrfCookie(): Promise<void> {
    await fetch(`${apiBaseUrl.replace(/\/api$/, '')}/sanctum/csrf-cookie`, {
        credentials: 'include',
        headers: {
            Accept: 'application/json',
        },
    });
}

async function request<T>(
    path: string,
    options: RequestInit = {},
): Promise<T> {
    const method = (options.method ?? 'GET').toUpperCase();

    if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) {
        await ensureCsrfCookie();
    }

    const xsrfToken = getXsrfToken();

    const response = await fetch(`${apiBaseUrl}${path}`, {
        ...options,
        credentials: 'include',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(xsrfToken ? { 'X-XSRF-TOKEN': xsrfToken } : {}),
            ...options.headers,
        },
    });

    const payload = (await response.json().catch(() => ({}))) as T | ApiError;

    if (!response.ok) {
        throw payload as ApiError;
    }

    return payload as T;
}

export const apiClient = {
    get<T>(path: string): Promise<T> {
        return request<T>(path);
    },

    post<T>(
        path: string,
        body: unknown,
        headers?: Record<string, string>,
    ): Promise<T> {
        return request<T>(path, {
            method: 'POST',
            body: JSON.stringify(body),
            headers,
        });
    },
};