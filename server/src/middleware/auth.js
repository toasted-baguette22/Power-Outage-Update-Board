import jwt from 'jsonwebtoken';
import User from '../models/User.js';

export async function optionalAuth(req, _res, next) {
  const header = req.headers.authorization;
  req.user = null;
  if (header?.startsWith('Bearer ')) {
    try {
      const payload = jwt.verify(header.slice(7), process.env.JWT_SECRET);
      req.user = await User.findById(payload.sub);
    } catch {
      req.user = null;
    }
  }
  next();
}

export function requireAuth(req, res, next) {
  if (!req.user) return res.status(401).json({ error: { code: 'unauthorized', message: 'Authentication required.' } });
  next();
}

export function requireDesk(req, res, next) {
  if (!req.user || !['desk', 'admin'].includes(req.user.role)) {
    return res.status(403).json({ error: { code: 'forbidden', message: 'Utility desk role required.' } });
  }
  next();
}
