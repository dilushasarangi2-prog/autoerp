/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

export function formatShiftTime(time: string): string {
    return time.length === 8 && time.endsWith(':00') ? time.slice(0, 5) : time;
}
