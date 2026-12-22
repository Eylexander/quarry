import { Alert, Badge, Button, Dialog, Spinner, bytesToString, formatDate, httpErrorToHuman } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { planQuery, useApplyPlan, versionsQuery, type Plan, type PlanRequest, type PlannedChange } from '../api';
import ProjectIcon from './ProjectIcon';

export interface ChangeRequest {
    title: string;
    request: PlanRequest;
    /** Lets the user pick another version of this project. */
    project?: string;
    /** Opens with the list of versions. */
    choose?: boolean;
}

/** Shows everything a change involves and asks once. */
export default function ChangeDialog({ uuid, title, request: initial, project, choose = false, onClose }: ChangeRequest & { uuid: string; onClose: () => void }) {
    const [request, setRequest] = useState(initial);
    const [choosing, setChoosing] = useState(choose);
    const { data: plan, error, isFetching } = useQuery(planQuery(uuid, request));
    const apply = useApplyPlan(uuid);
    const failure = apply.error ?? error;
    const nothing = plan !== undefined && plan.changes.length + plan.enable.length === 0;

    return (
        <Dialog open title={title} onClose={onClose} preventExternalClose={apply.isPending}>
            <div className='qy:grid qy:gap-4 qy:text-sm'>
                {project && choosing && (
                    <VersionList uuid={uuid} project={project} selected={selected(request, plan, project)} onSelect={(id) => setRequest({ versions: [id] })} />
                )}
                {failure && (
                    <Alert type='danger'>
                        <p>{httpErrorToHuman(failure)}</p>
                    </Alert>
                )}
                {plan ? <PlanDetails plan={plan} /> : !error && <Spinner centered />}
                {nothing && <p>This is already installed. Nothing has to change.</p>}
            </div>
            <Dialog.Footer>
                {project && !choosing && (
                    <Button.Text className='qy:mr-auto' onClick={() => setChoosing(true)}>
                        Other versions
                    </Button.Text>
                )}
                <Button.Text onClick={onClose}>Cancel</Button.Text>
                <Button
                    disabled={!plan || nothing || isFetching}
                    isLoading={apply.isPending}
                    onClick={() => plan && apply.mutate(plan, { onSuccess: onClose })}
                >
                    {choosing && plan?.changes.some((change) => change.replaces) ? 'Change version' : plan ? actionLabel(plan) : 'Install'}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

const selected = (request: PlanRequest, plan: Plan | undefined, project: string) =>
    'versions' in request ? request.versions[0] : plan?.changes.find((change) => change.project.id === project)?.version_id;

function actionLabel({ changes }: Plan) {
    const replaced = changes.filter((change) => change.replaces !== null).length;
    const added = changes.length - replaced;
    if (replaced === 0) return added > 1 ? `Install ${added}` : 'Install';
    const update = replaced > 1 ? `Update ${replaced}` : 'Update';
    return added > 0 ? `${update} and install ${added} more` : update;
}

const neededBy = (titles: string[]) => (titles.length > 0 ? `Needed by ${titles.join(', ')}` : null);

function PlanDetails({ plan }: { plan: Plan }) {
    return (
        <>
            {plan.conflicts.length > 0 && (
                <Alert type='warning' title='These do not go together'>
                    {plan.conflicts.map((conflict) => (
                        <p key={`${conflict.title} ${conflict.with}`}>
                            {conflict.title} does not work together with {conflict.with}.
                        </p>
                    ))}
                </Alert>
            )}
            {plan.missing.length > 0 && (
                <Alert type='warning' title='Not available for this server'>
                    <p>The server may not start without these. You would have to add them yourself.</p>
                    <ul className='qy:mt-2 qy:list-disc qy:pl-5'>
                        {plan.missing.map((missing) => (
                            <li key={missing.title}>
                                {missing.url ? (
                                    <a href={missing.url} target='_blank' rel='noreferrer' className='qy:underline'>
                                        {missing.title}
                                    </a>
                                ) : (
                                    missing.title
                                )}
                                , needed by {missing.needed_by.join(', ')}
                            </li>
                        ))}
                    </ul>
                </Alert>
            )}
            {/* What was asked for comes first; what it needs is done first, and so comes first in the plan. */}
            <ul className='qy:grid qy:max-h-80 qy:gap-3 qy:overflow-y-auto'>
                {[...plan.changes].reverse().map((change) => (
                    <PlannedRow key={change.version_id} change={change} />
                ))}
                {plan.enable.map((file) => (
                    <li key={file.path} className='qy:flex qy:items-center qy:gap-3'>
                        <ProjectIcon src={null} />
                        <div className='qy:min-w-0 qy:flex-1'>
                            <p className='qy:truncate qy:font-medium'>{file.title}</p>
                            <p className='qy:truncate qy:text-muted-foreground'>{neededBy(file.needed_by)}</p>
                        </div>
                        <Badge>Turned on</Badge>
                    </li>
                ))}
            </ul>
        </>
    );
}

function PlannedRow({ change }: { change: PlannedChange }) {
    const detail = [change.replaces ? null : change.version, bytesToString(change.size), neededBy(change.needed_by)].filter(Boolean).join(' · ');
    return (
        <li className='qy:flex qy:items-center qy:gap-3'>
            <ProjectIcon src={change.project.icon} />
            <div className='qy:min-w-0 qy:flex-1'>
                <p className='qy:truncate qy:font-medium'>{change.project.title}</p>
                {change.replaces && (
                    <p className='qy:truncate'>
                        {change.replaces} → {change.version}
                    </p>
                )}
                <p className='qy:truncate qy:text-muted-foreground'>{detail}</p>
            </div>
            {change.channel !== 'release' && <Badge tone='warning'>{change.channel}</Badge>}
        </li>
    );
}

function VersionList({ uuid, project, selected, onSelect }: { uuid: string; project: string; selected: string | undefined; onSelect: (id: string) => void }) {
    const { data, error } = useQuery(versionsQuery(uuid, project));
    if (error) {
        return (
            <Alert type='danger'>
                <p>{httpErrorToHuman(error)}</p>
            </Alert>
        );
    }
    if (!data) return <Spinner centered />;

    return (
        <fieldset className='qy:grid qy:max-h-52 qy:gap-1 qy:overflow-y-auto qy:rounded qy:border qy:border-border qy:p-2'>
            <legend className='qy:sr-only'>Version</legend>
            {data.map((version) => (
                <label key={version.id} className='qy:flex qy:cursor-pointer qy:items-center qy:gap-2 qy:rounded qy:px-2 qy:py-1 qy:hover:bg-muted'>
                    <input type='radio' name='version' checked={version.id === selected} onChange={() => onSelect(version.id)} />
                    <span className='qy:min-w-0 qy:flex-1 qy:truncate'>{version.version}</span>
                    {version.channel !== 'release' && <Badge tone='warning'>{version.channel}</Badge>}
                    <span className='qy:shrink-0 qy:text-muted-foreground'>{formatDate(version.published, 'MMM D, YYYY')}</span>
                </label>
            ))}
        </fieldset>
    );
}
