import { proxyBooking } from "../_shared.js";
export const onRequestGet = (context) => proxyBooking(context, "catalog");