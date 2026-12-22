import type { ReactNode } from 'react';

/** For what has to be downloaded by hand. */
export default function DownloadLink({ url, label, help, children }: { url: string; label: string; help: string; children: ReactNode }) {
    return (
        <a href={url} target='_blank' rel='noreferrer' aria-label={label} title={help} className='qy:shrink-0 qy:text-sm qy:underline'>
            {children}
        </a>
    );
}
