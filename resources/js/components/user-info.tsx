import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';
import type { User } from '@/types';

export function UserInfo({
    user,
    showEmail = false,
}: {
    user: User;
    showEmail?: boolean;
}) {
    const getInitials = useInitials();

    return (
        <>
            <Avatar className="h-8 w-8 overflow-hidden rounded-full">
                <AvatarImage src={user.avatar} alt={user.name} />
                <AvatarFallback className="rounded-lg bg-secondary text-secondary-foreground">
                    {getInitials(user.name)}
                </AvatarFallback>
            </Avatar>
            <div className="grid min-w-0 flex-1 text-left text-sm leading-tight">
                <span
                    className={
                        showEmail
                            ? 'font-medium break-words'
                            : 'truncate font-medium'
                    }
                    title={user.name}
                >
                    {user.name}
                </span>
                {showEmail && (
                    <span className="text-sm break-all text-muted-foreground">
                        {user.email}
                    </span>
                )}
            </div>
        </>
    );
}
