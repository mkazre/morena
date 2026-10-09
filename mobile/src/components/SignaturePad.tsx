// Finger signature pad: draws with SVG, exports a PNG (data URL) for POST /inspections/{id}/sign.
import { forwardRef, useImperativeHandle, useRef, useState } from 'react';
import { PanResponder, Platform, View } from 'react-native';
import Svg, { Path, Rect } from 'react-native-svg';
import { captureRef } from 'react-native-view-shot';
import { colors } from '../lib/theme';

export type SignaturePadHandle = { clear: () => void; isEmpty: () => boolean; toPng: () => Promise<string> };

export const SignaturePad = forwardRef<SignaturePadHandle, { height?: number; onDrawStart?: () => void; onDrawEnd?: () => void }>(
  function SignaturePad({ height = 170, onDrawStart, onDrawEnd }, ref) {
    const [paths, setPaths] = useState<string[]>([]);
    const current = useRef('');
    const [live, setLive] = useState('');
    const shot = useRef<View>(null);

    const responder = useRef(PanResponder.create({
      onStartShouldSetPanResponder: () => true,
      onMoveShouldSetPanResponder: () => true,
      onPanResponderTerminationRequest: () => false, // keep the gesture while signing (don't let the page scroll take it)
      onPanResponderGrant: (e) => {
        onDrawStart?.();
        const { locationX: x, locationY: y } = e.nativeEvent;
        current.current = `M${x.toFixed(1)},${y.toFixed(1)}`;
        setLive(current.current);
      },
      onPanResponderMove: (e) => {
        const { locationX: x, locationY: y } = e.nativeEvent;
        current.current += ` L${x.toFixed(1)},${y.toFixed(1)}`;
        setLive(current.current);
      },
      onPanResponderRelease: () => {
        const p = current.current;
        if (p) setPaths((ps) => [...ps, p]);
        current.current = '';
        setLive('');
        onDrawEnd?.();
      },
    })).current;

    useImperativeHandle(ref, () => ({
      clear: () => { setPaths([]); setLive(''); },
      isEmpty: () => paths.length === 0,
      toPng: async () => {
        const uri = await captureRef(shot, { format: 'png', quality: 1, result: Platform.OS === 'web' ? 'data-uri' : 'base64' });
        return uri.startsWith('data:') ? uri : 'data:image/png;base64,' + uri;
      },
    }), [paths]);

    return (
      <View style={{ height, borderRadius: 10, borderWidth: 1, borderStyle: 'dashed', borderColor: '#c4bfba', backgroundColor: '#fff', overflow: 'hidden' }} {...responder.panHandlers}>
        <View ref={shot} collapsable={false} style={{ flex: 1, backgroundColor: '#fff' }}>
          <Svg width="100%" height="100%">
            <Rect x="0" y="0" width="100%" height="100%" fill="#ffffff" />
            {paths.map((d, i) => <Path key={i} d={d} stroke={colors.ink} strokeWidth={2.4} strokeLinecap="round" strokeLinejoin="round" fill="none" />)}
            {live ? <Path d={live} stroke={colors.ink} strokeWidth={2.4} strokeLinecap="round" strokeLinejoin="round" fill="none" /> : null}
          </Svg>
        </View>
      </View>
    );
  },
);
