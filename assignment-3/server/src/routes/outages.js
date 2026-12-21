import { Router } from 'express';
import Outage from '../models/Outage.js';
import { requireAuth, requireDesk } from '../middleware/auth.js';

const router = Router();
const zones = {
  north: 'North Campus', south: 'South Campus', east: 'East Campus',
  west: 'West Campus', central: 'Central District'
};
const validServices = ['electricity', 'internet', 'water', 'street_lights'];

router.get('/lookups', (_req, res) => {
  res.json({ zones: Object.entries(zones).map(([code, name]) => ({ code, name })),
    services: validServices.map(key => ({ key, label: key.replace('_', ' ').replace(/\b\w/g, c => c.toUpperCase()) })) });
});

router.get('/summary', async (_req, res, next) => {
  try {
    const [active, awaiting, restored, top] = await Promise.all([
      Outage.countDocuments({ status: { $ne: 'restored' } }),
      Outage.countDocuments({ status: 'reported' }),
      Outage.aggregate([{ $match: { status: 'restored', restoredAt: { $ne: null } } },
        { $project: { duration: { $divide: [{ $subtract: ['$restoredAt', '$startedAt'] }, 3600000] } } },
        { $group: { _id: null, average: { $avg: '$duration' } } }]),
      Outage.aggregate([{ $match: { status: { $ne: 'restored' } } }, { $group: { _id: '$zone', count: { $sum: 1 } } }, { $sort: { count: -1 } }, { $limit: 1 }])
    ]);
    res.json({ active, awaitingVerification: awaiting,
      averageRestorationHours: restored[0]?.average ? Math.round(restored[0].average * 10) / 10 : null,
      topZone: top[0]?.count ? { zone: zones[top[0]._id] || top[0]._id, count: top[0].count } : null });
  } catch (error) { next(error); }
});

router.get('/', async (req, res, next) => {
  try {
    const query = {};
    if (req.query.zone && zones[req.query.zone]) query.zone = req.query.zone;
    if (req.query.status && ['reported', 'verified', 'crew', 'restored', 'active'].includes(req.query.status)) {
      query.status = req.query.status === 'active' ? { $ne: 'restored' } : req.query.status;
    }
    if (req.query.service && validServices.includes(req.query.service)) query.services = req.query.service;
    if (req.query.q?.trim()) {
      const search = req.query.q.trim().slice(0, 60).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      query.$or = ['reporterName', 'description', 'zoneName'].map(field => ({ [field]: { $regex: search, $options: 'i' } }));
    }
    const sortMap = { newest: { startedAt: -1 }, longest: { startedAt: 1 }, confirmed: { 'confirmedBy': -1 } };
    const sort = sortMap[req.query.sort] || sortMap.newest;
    const outages = await Outage.find(query).populate('createdBy', 'name').sort(sort).limit(200);
    res.json({ data: outages, meta: { count: outages.length } });
  } catch (error) { next(error); }
});

router.post('/', requireAuth, async (req, res, next) => {
  try {
    const body = req.body;
    if (!zones[body.zone]) return res.status(422).json({ error: { code: 'validation_failed', message: 'Invalid zone.', fields: { zone: 'Choose a valid zone.' } } });
    if (!['partial', 'full'].includes(body.severity)) return res.status(422).json({ error: { code: 'validation_failed', message: 'Invalid severity.', fields: { severity: 'Choose partial or full.' } } });
    if (typeof body.startedAt !== 'string' || Number.isNaN(Date.parse(body.startedAt)) || new Date(body.startedAt) > new Date()) {
      return res.status(422).json({ error: { code: 'validation_failed', message: 'Invalid start time.', fields: { startedAt: 'Use a valid time that is not in the future.' } } });
    }
    const windowStart = new Date(new Date(body.startedAt).getTime() - 6 * 3600000);
    const windowEnd = new Date(new Date(body.startedAt).getTime() + 6 * 3600000);
    const duplicate = await Outage.findOne({ zone: body.zone, status: { $ne: 'restored' }, startedAt: { $gte: windowStart, $lte: windowEnd } });
    if (duplicate && body.allowDuplicate !== true) return res.status(409).json({ error: { code: 'duplicate', message: 'An active report already exists nearby.', existing: { id: duplicate.id } } });
    const created = await Outage.create({
      zone: body.zone, zoneName: zones[body.zone], reporterName: body.reporterName,
      email: body.email || '', severity: body.severity, description: body.description,
      startedAt: body.startedAt, services: Array.isArray(body.services) ? body.services.filter(s => validServices.includes(s)) : [],
      confirmedBy: [req.user._id], createdBy: req.user._id,
      timeline: [{ type: 'reported', message: `Reported by ${body.reporterName.trim()}.`, at: new Date() }]
    });
    res.status(201).json({ data: created });
  } catch (error) { next(error); }
});

router.get('/:id', async (req, res, next) => {
  try {
    const outage = await Outage.findById(req.params.id);
    if (!outage) return res.status(404).json({ error: { code: 'not_found', message: 'Report not found.' } });
    res.json({ data: outage });
  } catch (error) { next(error); }
});

router.put('/:id', requireAuth, async (req, res, next) => {
  try {
    const outage = await Outage.findById(req.params.id);
    if (!outage) return res.status(404).json({ error: { code: 'not_found', message: 'Report not found.' } });
    const owner = outage.createdBy.toString() === req.user.id;
    if (!owner && !['desk', 'admin'].includes(req.user.role)) return res.status(403).json({ error: { code: 'forbidden', message: 'You can only edit reports you created.' } });
    if (outage.status === 'restored') return res.status(409).json({ error: { code: 'closed', message: 'Restored reports cannot be edited.' } });
    for (const key of ['reporterName', 'email', 'severity', 'description', 'services']) {
      if (req.body[key] !== undefined) outage[key] = req.body[key];
    }
    outage.timeline.push({ type: 'note', message: 'Report details edited.', at: new Date() });
    await outage.save();
    res.json({ data: outage });
  } catch (error) { next(error); }
});

router.delete('/:id', requireAuth, async (req, res, next) => {
  try {
    const outage = await Outage.findById(req.params.id);
    if (!outage) return res.status(404).json({ error: { code: 'not_found', message: 'Report not found.' } });
    const owner = outage.createdBy.toString() === req.user.id;
    if (!owner && !['desk', 'admin'].includes(req.user.role)) return res.status(403).json({ error: { code: 'forbidden', message: 'You can only delete reports you created.' } });
    await outage.deleteOne();
    res.status(204).send();
  } catch (error) { next(error); }
});

router.post('/:id/confirm', requireAuth, async (req, res, next) => {
  try {
    const outage = await Outage.findById(req.params.id);
    if (!outage) return res.status(404).json({ error: { code: 'not_found', message: 'Report not found.' } });
    if (outage.confirmedBy.some(id => id.toString() === req.user.id)) return res.status(409).json({ error: { code: 'already_confirmed', message: 'You already confirmed this report.' } });
    outage.confirmedBy.push(req.user._id);
    if (outage.confirmedBy.length >= 3 && outage.status === 'reported') {
      outage.status = 'verified';
      outage.timeline.push({ type: 'verified', message: 'Reached 3 confirmations - auto-verified.', at: new Date() });
    }
    await outage.save();
    res.json({ data: outage });
  } catch (error) { next(error); }
});

router.post('/:id/updates', requireAuth, requireDesk, async (req, res, next) => {
  try {
    const outage = await Outage.findById(req.params.id);
    if (!outage) return res.status(404).json({ error: { code: 'not_found', message: 'Report not found.' } });
    if (!['reported', 'verified', 'crew', 'restored'].includes(req.body.status)) return res.status(422).json({ error: { code: 'validation_failed', message: 'Invalid status.' } });
    const rank = { reported: 0, verified: 1, crew: 2, restored: 3 };
    if (rank[req.body.status] < rank[outage.status]) return res.status(422).json({ error: { code: 'invalid_transition', message: 'Status cannot move backwards.' } });
    outage.status = req.body.status;
    if (req.body.status === 'restored') outage.restoredAt = new Date();
    if (req.body.etrAt) outage.etrAt = new Date(req.body.etrAt);
    if (typeof req.body.etrNote === 'string') outage.etrNote = req.body.etrNote;
    outage.timeline.push({ type: req.body.status, message: req.body.note || `Status changed to ${req.body.status}.`, at: new Date() });
    await outage.save();
    res.json({ data: outage });
  } catch (error) { next(error); }
});

export default router;
