import type { ImgHTMLAttributes } from 'react';

export default function AppLogoIcon(
    props: ImgHTMLAttributes<HTMLImageElement>,
) {
    return (
        <img
            {...props}
            src="/brand/musicteacher-square.webp"
            alt="MusicTeacher.com"
            width={40}
            height={40}
        />
    );
}
