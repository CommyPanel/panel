type Props = {
    commit: string;
    url: string | null;
};

/** A commit's short hash, linking to its page at the Git host when there is one. */
export function CommitRef({ commit, url }: Props) {
    if (!url) return <>{commit}</>;

    return (
        <a
            href={url}
            target="_blank"
            rel="noopener noreferrer"
            className="link link-primary"
        >
            {commit}
        </a>
    );
}
