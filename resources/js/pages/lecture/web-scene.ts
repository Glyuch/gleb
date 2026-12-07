import type { Scene } from './scenes';

type TopicPoint = [title: string, text: string];
type TopicGroup = { title: string; points: TopicPoint[] };

export type InteractionModel =
    | 'payment'
    | 'card-payment'
    | 'interbank-payment'
    | 'credit'
    | 'budget'
    | 'insurance';

export type WebScene = Scene & {
    recap?: { slide: number; label: string };
    prompt?: string;
    body:
        | {
              layout: 'cover' | 'grid' | 'layers' | 'comparison';
              points: TopicPoint[];
          }
        | { layout: 'route'; groups: TopicGroup[] }
        | { layout: 'interactive'; model: InteractionModel };
};
