import { searchQuery, type Content } from '../api';
import { useText } from '../text';
import type { ChangeRequest } from './ChangeDialog';
import ProjectSearch from './ProjectSearch';

interface Props {
    uuid: string;
    content: Content;
    busy: boolean;
    onRequest: (request: ChangeRequest) => void;
}

export default function Browse({ uuid, content: { platform, sources, items }, busy, onRequest }: Props) {
    const t = useText();
    return (
        <ProjectSearch
            placeholder={t(`${platform.folder}.search`, { server: `${platform.label} ${platform.minecraft}` })}
            nothing={t('browse.nothing')}
            sources={sources}
            query={(params) => searchQuery(uuid, params)}
            installed={new Set(items.map((item) => item.project?.id))}
            busy={busy}
            onInstall={({ id, title }) => onRequest({ title: t('install_named', { title }), request: { project: id }, project: id })}
        />
    );
}
