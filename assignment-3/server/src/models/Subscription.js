import mongoose from 'mongoose';

const subscriptionSchema = new mongoose.Schema({
  user: { type: mongoose.Schema.Types.ObjectId, ref: 'User', required: true, unique: true },
  zones: [{ type: String, trim: true, maxlength: 30 }]
}, { timestamps: true });

export default mongoose.model('Subscription', subscriptionSchema);
