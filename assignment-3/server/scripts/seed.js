import 'dotenv/config';
import bcrypt from 'bcryptjs';
import mongoose from 'mongoose';
import { connectDatabase } from '../src/config/db.js';
import User from '../src/models/User.js';
import Outage from '../src/models/Outage.js';
import Subscription from '../src/models/Subscription.js';

await connectDatabase(process.env.MONGODB_URI);
await Promise.all([Outage.deleteMany({}), User.deleteMany({}), Subscription.deleteMany({})]);

const visitors = await User.create([
  { name: 'Muhammad Ahmad', email: 'ahmad@example.com', passwordHash: await bcrypt.hash('visitor123', 12), role: 'visitor' },
  { name: 'Utility Desk', email: 'desk@example.com', passwordHash: await bcrypt.hash('desk1234', 12), role: 'desk' },
  { name: 'System Admin', email: 'admin@example.com', passwordHash: await bcrypt.hash('admin1234', 12), role: 'admin' }
]);
const visitor = visitors[0];
const now = Date.now();
const reports = [
  ['north', 'North Campus', 'Partial residential block outage', 'partial', 'reported', 5, ['electricity'], 'Lights flickering and blocks 2-4 have no power.'],
  ['south', 'South Campus', 'Full hostels outage', 'full', 'verified', 8, ['electricity', 'internet'], 'South hostels have been without power since the evening.'],
  ['central', 'Central District', 'Street lighting failure', 'partial', 'crew', 3, ['street_lights'], 'Several street lights are dark beside the central road.'],
  ['east', 'East Campus', 'Power and internet interruption', 'full', 'verified', 12, ['electricity', 'internet'], 'East academic block lost power and wired internet.'],
  ['west', 'West Campus', 'Library electrical fault', 'partial', 'reported', 2, ['electricity', 'internet'], 'Library backup power is active but mains supply is intermittent.'],
  ['north', 'North Campus', 'Restored substation fault', 'full', 'restored', 24, ['electricity', 'water'], 'The substation fault was isolated and supply restored.']
];

for (const [zone, zoneName, description, severity, status, hoursAgo, services, detail] of reports) {
  const startedAt = new Date(now - hoursAgo * 3600000);
  await Outage.create({
    zone, zoneName, reporterName: visitor.name, email: '', severity, description: detail,
    startedAt, status, services, createdBy: visitor._id,
    confirmedBy: status === 'reported' ? [visitor._id] : [visitor._id, visitors[1]._id, visitors[2]._id],
    restoredAt: status === 'restored' ? new Date(now - 1 * 3600000) : null,
    timeline: [
      { type: 'reported', message: `Reported: ${description}.`, at: startedAt },
      ...(status === 'verified' ? [{ type: 'verified', message: 'Reached 3 confirmations - verified.', at: new Date(now - 2 * 3600000) }] : []),
      ...(status === 'crew' ? [{ type: 'crew', message: 'Utility crew dispatched.', at: new Date(now - 1 * 3600000) }] : []),
      ...(status === 'restored' ? [{ type: 'restored', message: 'Power restored by the utility desk.', at: new Date(now - 3600000) }] : [])
    ]
  });
}
await Subscription.create({ user: visitor._id, zones: ['north', 'central'] });
console.log('Seeded 3 users and 6 outage reports.');
await mongoose.disconnect();
