import { Router } from 'express';
import Subscription from '../models/Subscription.js';
import { requireAuth } from '../middleware/auth.js';

const router = Router();

router.get('/', requireAuth, async (req, res, next) => {
  try {
    const subscription = await Subscription.findOne({ user: req.user._id });
    res.json({ data: subscription?.zones || [] });
  } catch (error) { next(error); }
});

router.put('/', requireAuth, async (req, res, next) => {
  try {
    if (!Array.isArray(req.body.zones) || req.body.zones.length > 5) {
      return res.status(422).json({ error: { code: 'validation_failed', message: 'Zones must be an array of at most five codes.' } });
    }
    const zones = [...new Set(req.body.zones.filter(z => ['north', 'south', 'east', 'west', 'central'].includes(z)))];
    const subscription = await Subscription.findOneAndUpdate(
      { user: req.user._id }, { zones }, { upsert: true, new: true, runValidators: true }
    );
    res.json({ data: subscription.zones });
  } catch (error) { next(error); }
});

export default router;
