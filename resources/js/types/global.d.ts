import type { Auth } from '@/types/auth';

type CognitoReviewLink = {
    url: string;
    pending: boolean;
};

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            cognitoAdministration?: {
                settings: CognitoReviewLink | null;
                roleSetup: CognitoReviewLink | null;
            } | null;
            [key: string]: unknown;
        };
    }
}
