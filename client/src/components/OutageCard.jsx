export default function OutageCard({ outage, user, onConfirm, onEdit, onDelete, onDeskUpdate }) {
  const mine = outage.createdBy?._id === user?.id || outage.createdBy?.toString?.() === user?.id;
  const desk = ['desk', 'admin'].includes(user?.role);
  return (
    <article className="outage-card">
      <div className="card-heading">
        <div>
          <span className={`status status-${outage.status}`}>{outage.status}</span>
          <h3>{outage.zoneName}</h3>
        </div>
        <strong>{outage.severity}</strong>
      </div>
      <p className="description">{outage.description}</p>
      <dl className="card-meta">
        <div><dt>Started</dt><dd>{new Date(outage.startedAt).toLocaleString()}</dd></div>
        <div><dt>Confirmations</dt><dd>{outage.confirmedBy?.length || 0}</dd></div>
      </dl>
      {outage.services?.length > 0 && <div className="tags">{outage.services.map(service => <span key={service}>{service.replace('_', ' ')}</span>)}</div>}
      {outage.timeline?.length > 0 && <details><summary>Update timeline ({outage.timeline.length})</summary><ol className="timeline">{outage.timeline.map((event, index) => <li key={index}><strong>{event.type}</strong> <span>{event.message}</span><time>{new Date(event.at).toLocaleString()}</time></li>)}</ol></details>}
      <div className="card-actions">
        {outage.status !== 'restored' && <button className="btn" onClick={() => onConfirm(outage._id)} disabled={!user}>Confirm</button>}
        {(mine || desk) && outage.status !== 'restored' && <button className="btn ghost" onClick={() => onEdit(outage)}>Edit</button>}
        {(mine || desk) && <button className="btn danger" onClick={() => onDelete(outage._id)}>Delete</button>}
        {desk && outage.status !== 'restored' && <button className="btn ghost" onClick={() => onDeskUpdate(outage)}>Desk update</button>}
      </div>
    </article>
  );
}
