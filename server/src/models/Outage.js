import mongoose from 'mongoose';

const timelineSchema = new mongoose.Schema({
  type: { type: String, enum: ['reported', 'verified', 'crew', 'note', 'restored'], required: true },
  message: { type: String, required: true, maxlength: 280 },
  at: { type: Date, required: true, default: Date.now }
}, { _id: false });

const outageSchema = new mongoose.Schema({
  zone: { type: String, required: true, trim: true, maxlength: 30 },
  zoneName: { type: String, required: true, trim: true, maxlength: 80 },
  reporterName: { type: String, required: true, trim: true, minlength: 2, maxlength: 60 },
  email: { type: String, trim: true, lowercase: true, maxlength: 80, default: '' },
  severity: { type: String, enum: ['partial', 'full'], required: true },
  description: { type: String, required: true, trim: true, minlength: 10, maxlength: 280 },
  startedAt: { type: Date, required: true },
  status: { type: String, enum: ['reported', 'verified', 'crew', 'restored'], default: 'reported' },
  etrAt: { type: Date, default: null },
  etrNote: { type: String, trim: true, maxlength: 280, default: '' },
  restoredAt: { type: Date, default: null },
  services: [{ type: String, enum: ['electricity', 'internet', 'water', 'street_lights'] }],
  confirmedBy: [{ type: mongoose.Schema.Types.ObjectId, ref: 'User' }],
  createdBy: { type: mongoose.Schema.Types.ObjectId, ref: 'User', required: true },
  timeline: { type: [timelineSchema], default: [] }
}, { timestamps: true });

outageSchema.index({ zone: 1, status: 1, startedAt: -1 });
outageSchema.index({ description: 'text', reporterName: 'text', zoneName: 'text' });

export default mongoose.model('Outage', outageSchema);
