import 'dotenv/config';
import express from 'express';
import cors from 'cors';
import authRoutes from './routes/auth.js';
import outageRoutes from './routes/outages.js';
import subscriptionRoutes from './routes/subscriptions.js';
import { optionalAuth } from './middleware/auth.js';

export function createApp() {
  const app = express();
  app.use(cors({ origin: process.env.CLIENT_ORIGIN || 'http://localhost:5173', credentials: true }));
  app.use(express.json({ limit: '16kb' }));
  app.use(optionalAuth);

  app.get('/api/health', (_req, res) => res.json({ status: 'ok' }));
  app.use('/api/auth', authRoutes);
  app.use('/api/outages', outageRoutes);
  app.use('/api/subscriptions', subscriptionRoutes);

  app.use((req, res) => res.status(404).json({ error: { code: 'not_found', message: `Unknown endpoint: ${req.method} ${req.path}` } }));
  app.use((err, _req, res, _next) => {
    if (err instanceof SyntaxError) return res.status(400).json({ error: { code: 'bad_json', message: 'Invalid JSON.' } });
    if (err?.name === 'ValidationError') {
      const fields = Object.fromEntries(Object.entries(err.errors).map(([key, value]) => [key, value.message]));
      return res.status(422).json({ error: { code: 'validation_failed', message: 'Please fix the highlighted fields.', fields } });
    }
    if (err?.code === 11000) return res.status(409).json({ error: { code: 'duplicate', message: 'That value already exists.' } });
    console.error(err);
    res.status(500).json({ error: { code: 'server_error', message: 'Something went wrong on the server.' } });
  });
  return app;
}
