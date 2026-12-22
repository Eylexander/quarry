import { Fragment, type ReactNode } from 'react';

export interface Tab<Id extends string> {
    id: Id;
    label: string;
    /** Starts another kind of tabs. */
    separate?: boolean;
}

interface Props<Id extends string> {
    label: string;
    tabs: Tab<Id>[];
    open: Id;
    onOpen: (id: Id) => void;
    children: ReactNode;
    /** Shown between the tabs and the open one, whichever that is. */
    notices?: ReactNode;
    /** Shown after the tabs, on the other side. */
    end?: ReactNode;
}

/** With a single tab there is nothing to choose, so only its content is shown. */
export default function Tabs<Id extends string>({ label, tabs, open, onOpen, children, notices, end }: Props<Id>) {
    if (tabs.length < 2) {
        return (
            <div className='qy:grid qy:gap-4'>
                {end && <div className='qy:flex qy:justify-end'>{end}</div>}
                {notices}
                <div>{children}</div>
            </div>
        );
    }

    return (
        <div className='qy:grid qy:gap-4'>
            <div className='qy:flex qy:border-b qy:border-border'>
                <div role='tablist' aria-label={label} className='qy:flex qy:min-w-0 qy:flex-1 qy:gap-1 qy:overflow-x-auto'>
                    {tabs.map((tab, index) => (
                        <Fragment key={tab.id}>
                            {tab.separate && index > 0 && <span aria-hidden='true' className='qy:mx-2 qy:my-2 qy:shrink-0 qy:border-l qy:border-border' />}
                            <button
                                type='button'
                                role='tab'
                                id={`quarry-tab-${tab.id}`}
                                aria-selected={open === tab.id}
                                aria-controls='quarry-panel'
                                className='qy:shrink-0 qy:cursor-pointer qy:border-b-2 qy:border-transparent qy:px-4 qy:py-2 qy:text-sm qy:text-muted-foreground qy:aria-selected:border-current qy:aria-selected:text-foreground'
                                onClick={() => onOpen(tab.id)}
                            >
                                {tab.label}
                            </button>
                        </Fragment>
                    ))}
                </div>
                {end}
            </div>
            {notices}
            <div id='quarry-panel' role='tabpanel' aria-labelledby={`quarry-tab-${open}`}>
                {children}
            </div>
        </div>
    );
}
