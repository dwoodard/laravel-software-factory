import { ref } from 'vue';

// A worktree file a person opened to look at. The focus pane shows it over whatever it showed before, until it is closed.
export type OpenFile = { handle: string; agent: string; path: string };

export const openFile = ref<OpenFile | null>(null);
