import { ref } from 'vue';

// A worktree file a person opened to look at. The focus pane shows it over whatever it showed before, until it is closed.
export type OpenFile = {
    handle: string;
    agent: string;
    path: string;
    /** The worktree's changed files, so the pane can step to the next one. */
    files?: string[];
    /** What the pane shows first: the change, or the file as it is now. */
    tab?: 'diff' | 'file';
};

export const openFile = ref<OpenFile | null>(null);
