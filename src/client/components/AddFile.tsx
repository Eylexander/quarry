import { Button, httpErrorToHuman, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useRef, type ChangeEvent } from 'react';
import { useUpload, type Content } from '../api';

const MIB = 1024 * 1024;

/** For files that are not on Modrinth. */
export default function AddFile({ uuid, content: { platform, items }, busy }: { uuid: string; content: Content; busy: boolean }) {
    const input = useRef<HTMLInputElement>(null);
    const upload = useUpload(uuid, platform.folder!);
    const limit = useCurrentServerRequired().attributes.upload_size;

    const refuse = (file: File) => {
        if (!/^[^./\\][^/\\]*\.jar$/.test(file.name)) return `${file.name} is not a .jar file.`;
        // Uploading over a jar that the server has open can crash it.
        if (items.some((item) => item.name === file.name)) return `${file.name} is already installed. Remove it first.`;
        return limit && file.size > limit * MIB ? `${file.name} is larger than the ${limit} MiB this server accepts.` : null;
    };

    const add = (event: ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file) return;
        const reason = refuse(file);
        if (reason) {
            toast.error(reason);
            return;
        }
        upload.mutate(file, {
            onSuccess: () => toast.success(`${file.name} was added.`),
            onError: (error) => toast.error(httpErrorToHuman(error)),
        });
    };

    return (
        <>
            <input ref={input} type='file' accept='.jar' aria-label='Add a file' className='qy:sr-only' tabIndex={-1} onChange={add} />
            <Button isSecondary className='qy:whitespace-nowrap' disabled={busy} isLoading={upload.isPending} onClick={() => input.current?.click()}>
                Add file
            </Button>
        </>
    );
}
