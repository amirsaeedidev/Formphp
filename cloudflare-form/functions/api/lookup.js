import { proxyBooking } from "../_shared.js";
export const onRequestPost = (context) => proxyBooking(context, "lookup");