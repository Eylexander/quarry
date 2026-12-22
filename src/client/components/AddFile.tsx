import { Button, httpErrorToHuman, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useRef, type ChangeEvent } from 'react';
import { useUpload, type Content } from '../api';
import { useText } from '../text';

const MIB = 1024 * 1024;

/** For files that Quarry cannot find or may not download. */
export default function AddFile({ uuid, content: { platform, items }, busy }: { uuid: string; content: Content; busy: boolean }) {
    const t = useText();
    const input = useRef<HTMLInputElement>(null);
    const upload = useUpload(uuid, platform.folder!, t('add.refused'));
    const limit = useCurrentServerRequired().attributes.upload_size;

    const refuse = (file: File) => {
        if (!/^[^./\\][^/\\]*\.jar$/.test(file.name)) return t('add.not_jar', { name: file.name });
        // Uploading over a jar that the server has open can crash it.
        if (items.some((item) => item.name === file.name)) return t('add.exists', { name: file.name });
        return limit && file.size > limit * MIB ? t('add.too_large', { name: file.name, limit }) : null;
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
            onSuccess: () => toast.success(t('add.done', { name: file.name })),
            onError: (error) => toast.error(httpErrorToHuman(error)),
        });
    };

    return (
        <>
            <input ref={input} type='file' accept='.jar' aria-label={t('add.label')} className='qy:sr-only' tabIndex={-1} onChange={add} />
            <Button isSecondary className='qy:whitespace-nowrap' disabled={busy} isLoading={upload.isPending} onClick={() => input.current?.click()}>
                {t('add.button')}
            </Button>
        </>
    );
}
