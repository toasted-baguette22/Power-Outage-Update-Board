export function Loading() {
  return <div className="state" role="status"><span className="spinner" />Loading reports...</div>;
}

export function Empty({ onReset }) {
  return <div className="state empty-state"><h3>No reports match</h3><p>Clear your filters or submit a new outage report.</p>{onReset && <button className="btn ghost" onClick={onReset}>Clear filters</button>}</div>;
}

export function ErrorState({ message, onRetry }) {
  return <div className="state error-state" role="alert"><h3>Could not load reports</h3><p>{message}</p><button className="btn" onClick={onRetry}>Try again</button></div>;
}
