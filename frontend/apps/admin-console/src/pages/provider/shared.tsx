import type { DueStatus } from "@gym-platform/api-client";
import { STATUS_LABEL } from "./format";

export function StatusBadge({ status }: { status: DueStatus }) {
  return (
    <span className="due-status" data-status={status}>
      {STATUS_LABEL[status]}
    </span>
  );
}
export function Pager({
  page,
  total,
  size = 25,
  onPage,
}: {
  page: number;
  total: number;
  size?: number;
  onPage: (page: number) => void;
}) {
  const pages = Math.max(1, Math.ceil(total / size));
  return (
    <div className="pagination">
      <button className="action-button secondary" disabled={page <= 1} onClick={() => onPage(page - 1)}>
        Précédent
      </button>
      <span>
        Page {page} / {pages}
      </span>
      <button className="action-button secondary" disabled={page >= pages} onClick={() => onPage(page + 1)}>
        Suivant
      </button>
    </div>
  );
}
